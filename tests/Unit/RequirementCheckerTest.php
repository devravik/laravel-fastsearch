<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Unit;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Installation\RequirementChecker;
use DevRavik\FastSearch\Installation\RequirementResult;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class RequirementCheckerTest extends TestCase
{
    public function test_warns_when_running_daemon_lacks_build_metadata(): void
    {
        $checker = new RequirementChecker;
        $method = new ReflectionMethod($checker, 'checkDaemonAndProtocol');

        /** @var RequirementResult $result */
        $result = $method->invoke($checker, [
            'running' => true,
            'protocol_version' => ProtocolFrame::VERSION,
            'engine_version' => '0.1.0',
            'package_release' => null,
            'git_sha' => null,
            'running_exe_deleted' => false,
        ], '/tmp/test.sock', '/tmp/test.log', true);

        $this->assertSame(RequirementResult::STATUS_WARN, $result->status);
        $this->assertStringContainsString('without build metadata', $result->summary);
        $this->assertStringContainsString('fastsearch:install --force', (string) $result->remediation);
    }

    public function test_warns_when_running_daemon_executable_was_replaced_on_disk(): void
    {
        $checker = new RequirementChecker;
        $method = new ReflectionMethod($checker, 'checkDaemonAndProtocol');

        /** @var RequirementResult $result */
        $result = $method->invoke($checker, [
            'running' => true,
            'protocol_version' => ProtocolFrame::VERSION,
            'engine_version' => '0.1.0',
            'package_release' => 'v0.3.0-beta.13',
            'git_sha' => 'a1c1c3a',
            'running_exe_deleted' => true,
        ], '/tmp/test.sock', '/tmp/test.log', true);

        $this->assertSame(RequirementResult::STATUS_WARN, $result->status);
        $this->assertStringContainsString('stale binary replaced on disk', $result->summary);
    }

    public function test_passes_when_running_daemon_has_matching_protocol_and_build_metadata(): void
    {
        $checker = new RequirementChecker;
        $method = new ReflectionMethod($checker, 'checkDaemonAndProtocol');

        /** @var RequirementResult $result */
        $result = $method->invoke($checker, [
            'running' => true,
            'protocol_version' => ProtocolFrame::VERSION,
            'engine_version' => '0.1.0',
            'package_release' => 'v0.3.0-beta.13',
            'git_sha' => 'a1c1c3a',
            'running_exe_deleted' => false,
        ], '/tmp/test.sock', '/tmp/test.log', true);

        $this->assertSame(RequirementResult::STATUS_PASS, $result->status);
        $this->assertStringContainsString('release v0.3.0-beta.13', $result->summary);
        $this->assertStringContainsString('sha a1c1c3a', $result->summary);
    }
}
