<?php

namespace TrustPortIdentity\Beacon\Tests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Orchestra\Testbench\TestCase;
use TrustPortIdentity\Beacon\BeaconClient;
use TrustPortIdentity\Beacon\DefenderClient;
use TrustPortIdentity\Beacon\DefenderMiddleware;

class DefenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function makeClient(int $reconThreshold = 3): DefenderClient
    {
        return new DefenderClient(
            apiKey: 'test_key',
            serviceName: 'test-service',
            ingestUrl: 'http://127.0.0.1:9',
            enabled: true,
            simulated: false,
            syncIntervalSeconds: 60,
            blockStatusCode: 403,
            reconThreshold: $reconThreshold,
            reconWindowSeconds: 300,
            localBanSeconds: 900,
        );
    }

    public function test_extracts_cloudflare_real_ip_and_respects_private_ip_guard(): void
    {
        $client = $this->makeClient();
        $req = Request::create('/api/login', 'POST', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $req->headers->set('CF-Connecting-IP', '198.51.100.42');

        $this->assertSame('198.51.100.42', $client->extractIp($req));
        $this->assertTrue($client->isPrivateOrLoopback('127.0.0.1'));
        $this->assertTrue($client->isPrivateOrLoopback('10.0.0.5'));
        $this->assertFalse($client->isPrivateOrLoopback('198.51.100.42'));
    }

    public function test_stream_delta_blocks_ip_and_cidr_and_respects_allowlist(): void
    {
        $client = $this->makeClient();
        $state = ['ips' => [], 'cidrs' => [], 'allow' => []];

        $client->applyStreamDelta($state, [
            'added' => [
                ['id' => 'd1', 'type' => 'ban', 'value' => '198.51.100.10', 'scenario' => 'recon_scan', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)],
                ['id' => 'd2', 'type' => 'ban', 'value' => '203.0.113.0/24', 'scenario' => 'bot_swarm', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)],
                ['id' => 'd3', 'type' => 'allow', 'value' => '203.0.113.5', 'scenario' => 'allowlist', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)],
            ],
            'deleted' => [],
            'sync_time' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
        Cache::put('beacon:defender:state', $state, 3600);

        $this->assertNotNull($client->checkIp('198.51.100.10'));
        $this->assertNotNull($client->checkIp('203.0.113.99'));
        $this->assertNull($client->checkIp('203.0.113.5'));
        $this->assertNull($client->checkIp('8.8.8.8'));
    }

    public function test_middleware_blocks_local_heuristics_and_arrests_repeat_scanners(): void
    {
        $defender = $this->makeClient(reconThreshold: 3);
        $beacon = new BeaconClient('test_key', 'test-service', 'http://127.0.0.1:9');
        $mw = new DefenderMiddleware($defender, $beacon);

        // Prevent network call in syncDecisions
        Cache::put('beacon:defender:state', ['ips' => [], 'cidrs' => [], 'allow' => [], 'checked_at' => time()], 3600);

        // 1. SQLi heuristic blocked immediately
        $sqliReq = Request::create('/api/users?id=1%20union%20select%201', 'GET');
        $sqliReq->headers->set('CF-Connecting-IP', '198.51.100.77');
        $sqliRes = $mw->handle($sqliReq, fn () => response('ok', 200));
        $this->assertSame(403, $sqliRes->getStatusCode());
        $this->assertSame('blocked', $sqliRes->headers->get('X-Beacon-Defender'));

        // 2. Recon burst: 3x 404 from public IP arrests the IP
        for ($i = 0; $i < 3; $i++) {
            $probe = Request::create("/nonexistent-{$i}", 'GET');
            $probe->headers->set('CF-Connecting-IP', '198.51.100.88');
            $res = $mw->handle($probe, fn () => response('not found', 404));
            $this->assertSame(404, $res->getStatusCode());
        }

        // 4th request (even to a valid route) is now arrested with 403
        $clean = Request::create('/api/mdas', 'GET');
        $clean->headers->set('CF-Connecting-IP', '198.51.100.88');
        $blocked = $mw->handle($clean, fn () => response('ok', 200));
        $this->assertSame(403, $blocked->getStatusCode());
        $this->assertSame('blocked', $blocked->headers->get('X-Beacon-Defender'));
    }
}
