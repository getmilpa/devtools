<?php

/**
 * This file is part of milpa/devtools — the generate-verify-inspect developer loop of the Milpa
 * PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Tools\PreRelease;

use Milpa\DevTools\Tools\PreRelease\ComposedStack;
use Milpa\DevTools\Tools\PreRelease\Files;
use Milpa\DevTools\Tools\PreRelease\Incomplete;
use Milpa\DevTools\Tools\PreRelease\Isolation;
use Milpa\DevTools\Tools\PreRelease\Signer;
use Milpa\DevTools\Tools\PreRelease\Verdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Workbench.php';

/** Several capabilities in one house: they install, answer, refuse, and leave as they came. */
final class AStackComposesAndWithdrawsTest extends TestCase
{
    use Workbench;

    private const OPERATE = ['milpa/admin', 'milpa/mcp-server', 'milpa/openapi'];

    private const SERVE = ['milpa/idempotency-receipts', 'milpa/roadrunner', 'milpa/telemetry', 'milpa/webhooks', 'milpa/forms'];

    /** What the isolation probe prints when nothing crosses from one request to the next. */
    private const ISOLATED = [
        'answers' => [
            ['status' => 200, 'body' => ['tenant' => 'a', 'remembered' => null, 'call' => 1]],
            ['status' => 200, 'body' => ['tenant' => 'a', 'remembered' => null, 'call' => 1]],
            ['status' => 200, 'body' => ['tenant' => 'b', 'remembered' => null, 'call' => 2]],
            ['status' => 403, 'body' => null],
            ['status' => 200, 'body' => ['tenant' => null, 'remembered' => null, 'call' => 3]],
            ['status' => 409, 'body' => null],
            ['status' => 401, 'body' => null],
            ['status' => 200, 'body' => ['tenant' => null, 'remembered' => null, 'call' => 4]],
        ],
        'calls' => 4,
        'spans' => 8,
        'leaked' => false,
        'stopped' => 'graceful_shutdown',
    ];

    /** @param list<string> $stack its last package is the one added and taken back */
    private function prove(array $stack, string $fault = '', ?string $candidate = 'milpa/openapi', mixed $isolation = self::ISOLATED): Verdict
    {
        $house = FakeHouse::build($this->bench . '/house', $fault, $candidate === null ? [] : [$candidate => '1.4.0']);
        // The probe asks for this file first; here it answers in place of the packages it would load.
        Files::write($house->root . '/vendor/autoload.php', '<?php echo ' . var_export((string) json_encode($isolation), true) . '; exit(0);');
        mkdir($this->bench . '/keys');
        $verdict = $this->verdict();
        ComposedStack::prove($house->with(['GNUPGHOME' => $this->bench . '/keys']), \array_slice($stack, 0, -1), \array_slice($stack, -1), $candidate, $verdict);

        return $verdict;
    }

    public function testAStackWithEverySurfacePasses(): void
    {
        self::assertClean($this->prove(self::OPERATE));
        self::assertStringContainsString('milpa/openapi 1.4.0', implode("\n", $this->said));
    }

    public function testAStackForWorkersPasses(): void
    {
        self::assertClean($this->prove(self::SERVE, candidate: 'milpa/forms'));
    }

    public function testTheSameStackIsProvenWithoutACandidate(): void
    {
        self::assertClean($this->prove(self::OPERATE, candidate: null));
    }

    /** @return iterable<string, array{string}> */
    public static function incompleteActivation(): iterable
    {
        yield 'without boot evidence' => ['only an invitation'];
        yield 'rejected' => ['invitation then refusal'];
        yield 'malformed' => ['truncated invitation'];
    }

    #[DataProvider('incompleteActivation')]
    public function testAnInvitationAloneCannotProveBootOrAppearInTheLog(string $fault): void
    {
        $verdict = $this->prove(['milpa/auth'], $fault, 'milpa/auth');
        self::assertOnlyBroke('enable milpa/auth', $verdict);
        self::assertStringNotContainsString('private invitation', implode("\n", $this->said));
        self::assertStringNotContainsString('first_passkey', implode("\n", $verdict->regressions()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function faults(): iterable
    {
        yield 'a sibling that does not install' => ['cannot enable milpa/admin', 'enable milpa/admin'];
        yield 'a candidate that does not install' => ['cannot enable milpa/openapi', 'enable milpa/openapi'];
        yield 'packages that do not boot' => ['the packages do not boot', 'enable milpa/admin'];
        yield 'a declaration that does not boot' => ['the declaration does not boot', 'enable milpa/admin'];
        yield 'a plugin that is refused' => ['a plugin is refused', 'enable milpa/admin'];
        yield 'a house that answers nothing' => ['the house is dark', 'the house answers before anything is added'];
        yield 'a package the lock forgets' => ['the lock forgets milpa/admin', 'one lock holds the whole stack'];
        yield 'a class defined twice' => ['a class is defined twice', 'no class is defined twice'];
        yield 'a command that reads something else' => ['coa reads something else', 'the terminal reads'];
        yield 'an unsigned command that writes' => ['coa writes unsigned', 'an unsigned command writes nothing'];
        yield 'an unsigned command that says it wrote' => ['coa says it wrote', 'an unsigned command writes nothing'];
        yield 'an unsigned web write' => ['the web writes unsigned', 'an unsigned web write is refused'];
        yield 'a truncated body' => ['truncated JSON is a crash', 'a truncated body is refused'];
        yield 'a failure that shows its reason' => ['a failure leaks', 'a failure keeps its reason'];
        yield 'a missing page that repeats the path' => ['a 404 repeats the path', 'a missing page is legible'];
        yield 'a HEAD that is not routed' => ['a HEAD is not routed', 'a HEAD is its GET without the body'];
        yield 'a HEAD that finds what is missing' => ['a HEAD finds what is missing', 'a HEAD is its GET without the body'];
        yield 'a HEAD with another length' => ['a HEAD says it is empty', 'a HEAD is its GET without the body'];
        yield 'a HEAD of a missing page with another length' => ['a HEAD of a missing page says it is empty', 'a HEAD is its GET without the body'];
        yield 'a document without a route' => ['the document hides a route', 'OpenAPI describes what is exposed'];
        yield 'a panel that fails' => ['the panel fails', 'the panel answers'];
        yield 'a protocol with a notice in it' => ['mcp prints a notice', 'MCP reads and refuses'];
        yield 'a protocol without a handshake' => ['mcp has no handshake', 'MCP reads and refuses'];
        yield 'a protocol that hides a tool' => ['mcp hides a tool', 'MCP reads and refuses'];
        yield 'a protocol that reads something else' => ['mcp reads something else', 'MCP reads and refuses'];
        yield 'a protocol that writes unsigned' => ['mcp writes unsigned', 'MCP reads and refuses'];
        yield 'a protocol that says it wrote' => ['mcp says it wrote', 'MCP reads and refuses'];
        yield 'a protocol that stops halfway' => ['mcp answers half', 'MCP reads and refuses'];
        yield 'a file nobody takes back' => ['enabling milpa/openapi writes elsewhere', 'what was added can be taken back'];
        yield 'a way back that does not install' => ['the way back does not install', 'what was added can be taken back'];
        yield 'a package that stays' => ['the way back keeps a package', 'what was added can be taken back'];
        yield 'a command that stays' => ['a command stays', 'what was added can be taken back'];
    }

    #[DataProvider('faults')]
    public function testOneFaultBreaksOneCheck(string $fault, string $check): void
    {
        self::assertOnlyBroke($check, $this->prove(self::OPERATE, $fault));
    }

    /** The same stack with the package that brings the doctor. */
    private const DOCTORED = ['milpa/devtools', ...self::OPERATE];

    public function testTheDoctorOfTheStackSaysTheServiceIsHealthy(): void
    {
        self::assertClean($this->prove(self::DOCTORED));
        self::assertContains('ok    the doctor finds the service healthy: exit 0 and ci_ok', $this->said);
    }

    public function testAStackWithoutTheDoctorIsNotAskedForIt(): void
    {
        self::assertClean($this->prove(self::OPERATE, 'the service is down'));
        self::assertStringNotContainsString('the doctor', implode("\n", $this->said));
    }

    /** The gate also runs on the runtimes that came before the flag, and has to pass there without claiming what it did not ask. */
    public function testADoctorThatCannotFailOnTheServiceIsAskedWhatItKnows(): void
    {
        self::assertClean($this->prove(self::DOCTORED, 'an older doctor'));
        self::assertContains('ok    the doctor finds the service healthy: exit 0, from a doctor without --ci', $this->said);
    }

    /** @return iterable<string, array{string}> */
    public static function doctorsThatFindSomething(): iterable
    {
        yield 'the service is down' => ['the service is down'];
        yield 'it says so and ends in 0' => ['the doctor only says it'];
        yield 'it ends in 1 and does not say so' => ['the doctor only ends in it'];
        yield 'its document is not one' => ['the doctor prints a notice'];
        yield 'it cannot say what it takes' => ['the doctor has no help'];
        yield 'an older one finds a fault' => ['an older doctor finds a fault'];
    }

    #[DataProvider('doctorsThatFindSomething')]
    public function testADoctorThatFindsSomethingIsARegression(string $fault): void
    {
        self::assertOnlyBroke('the doctor finds the service healthy', $this->prove(self::DOCTORED, $fault));
    }

    public function testAFileAddedToConfigIsTakenBack(): void
    {
        self::assertClean($this->prove(self::OPERATE, 'enabling milpa/openapi adds a file to config'));
        self::assertFileDoesNotExist($this->bench . '/house/config/extra.php');
    }

    public function testARegistryThatIsDownOnTheWayBackIsAGap(): void
    {
        $verdict = $this->prove(self::OPERATE, 'the registry is down on the way back');
        self::assertSame([], $verdict->regressions());
        self::assertSame(['what was added can be taken back'], array_keys($verdict->gaps()));
    }

    public function testARouteThatStaysIsARegression(): void
    {
        self::assertOnlyBroke('what was added can be taken back', $this->prove(['milpa/openapi', 'milpa/admin'], 'a route stays', 'milpa/admin'));
    }

    public function testAProtocolThatAnswersWhileItIsOffIsARegression(): void
    {
        self::assertOnlyBroke('MCP stays off', $this->prove(self::SERVE, 'mcp answers while it is off', 'milpa/forms'));
    }

    public function testAnotherVersionThanTheCandidateIsAGap(): void
    {
        $verdict = $this->prove(self::OPERATE, 'the published one is installed');
        self::assertSame([], $verdict->regressions());
        self::assertSame(['the house runs the candidate' => 'This house runs milpa/openapi 1.4.0, and the candidate is 1.4.0 and local.'], $verdict->gaps());
        self::assertSame(2, $verdict->close());
    }

    /** @return iterable<string, array{array<int|string, mixed>}> what one leak changes in the answers of the worker */
    public static function leaks(): iterable
    {
        yield 'the replay ran again' => [['answers' => [1 => ['body' => ['call' => 2]]]]];
        yield 'a tenant got the receipt of another' => [['answers' => [2 => ['body' => ['tenant' => 'a', 'call' => 1]]]]];
        yield 'a tenant is remembered' => [['answers' => [2 => ['body' => ['remembered' => 'a']]]]];
        yield 'a write without a tenant passed' => [['answers' => [3 => ['status' => 200]]]];
        yield 'a delivery passed twice' => [['answers' => [5 => ['status' => 200]]]];
        yield 'a forged delivery passed' => [['answers' => [6 => ['status' => 200]]]];
        yield 'a tenant outlives its request' => [['answers' => [7 => ['body' => ['tenant' => 'b']]]]];
        yield 'the handler ran once more' => [['calls' => 5]];
        yield 'a request left no span' => [['spans' => 7]];
        yield 'a secret is in a span' => [['leaked' => true]];
        yield 'the worker stopped dirty' => [['stopped' => 'scope_reset_failed']];
    }

    /** @param array<int|string, mixed> $leak */
    #[DataProvider('leaks')]
    public function testOneLeakInAWorkerIsARegression(array $leak): void
    {
        self::assertOnlyBroke('a worker keeps its requests apart', $this->prove(self::SERVE, '', 'milpa/forms', array_replace_recursive(self::ISOLATED, $leak)));
    }

    public function testAWorkerThatPrintsNoAnswerIsARegression(): void
    {
        self::assertOnlyBroke('a worker keeps its requests apart', $this->prove(self::SERVE, '', 'milpa/forms', 'nothing'));
    }

    public function testTheIsolationProbeIsValidPhp(): void
    {
        self::assertStringStartsWith('No syntax errors', (string) shell_exec(escapeshellarg(\PHP_BINARY) . ' -l ' . escapeshellarg(Isolation::PROBE)));
    }

    /** @return iterable<string, array{string, string, bool, array{list<string>, list<string>}}> */
    public static function choices(): iterable
    {
        $operate = ['milpa/auth', 'milpa/admin', 'milpa/agent', 'milpa/devtools', 'milpa/mcp-server', 'milpa/openapi'];
        $serve = ['milpa/sql', 'milpa/idempotency-receipts', 'milpa/forms', 'milpa/roadrunner', 'milpa/telemetry', 'milpa/webhooks'];
        yield 'the stack it belongs to' => ['auto', 'milpa/forms', false, [array_values(array_diff($serve, ['milpa/forms'])), ['milpa/forms']]];
        yield 'admin requires auth and must follow it' => ['auto', 'milpa/auth', false, [\array_slice($operate, 2), ['milpa/auth', 'milpa/admin']]];
        yield 'devtools requires data and must follow it' => ['auto', 'milpa/data', false, [array_values(array_diff($operate, ['milpa/devtools'])), ['milpa/data', 'milpa/devtools']]];
        yield 'sql requires data and must follow it' => ['serve', 'milpa/data', false, [array_values(array_diff($serve, ['milpa/sql'])), ['milpa/data', 'milpa/sql']]];
        yield 'auth without admin' => ['serve', 'milpa/auth', false, [$serve, ['milpa/auth']]];
        yield 'the other one, by name' => ['serve', 'milpa/admin', false, [$serve, ['milpa/admin']]];
        yield 'a package of neither' => ['auto', 'milpa/testing', false, [$operate, ['milpa/testing']]];
        yield 'a package every house has' => ['auto', 'milpa/http', true, [[], $operate]];
        yield 'a package every house has, by name' => ['serve', 'milpa/http', true, [[], $serve]];
    }

    /** @param array{list<string>, list<string>} $expected */
    #[DataProvider('choices')]
    public function testTheStackIsChosenFromThePackage(string $choice, string $package, bool $everywhere, array $expected): void
    {
        self::assertSame($expected, ComposedStack::of($choice, $package, $everywhere));
    }

    public function testAnotherStackIsAGap(): void
    {
        $this->expectException(Incomplete::class);
        ComposedStack::of('everything', 'milpa/forms', false);
    }

    public function testAMachineWithoutAWorkingGpgIsAGap(): void
    {
        Files::write($this->bench . '/gpg', "#!/bin/sh\nexit 2\n");
        chmod($this->bench . '/gpg', 0755);
        $path = (string) getenv('PATH');
        putenv('PATH=' . $this->bench . ':' . $path);
        try {
            Signer::create();
            self::fail('a key was made');
        } catch (Incomplete $gap) {
            self::assertStringContainsString('gpg', $gap->getMessage());
        } finally {
            putenv("PATH=$path");
        }
    }

    public function testAKeyLivesAsLongAsItsProof(): void
    {
        $signer = Signer::create();
        $home = $signer->environment()['GNUPGHOME'];
        self::assertDirectoryExists($home);
        self::assertStringContainsString('ed25519', (string) shell_exec('GNUPGHOME=' . escapeshellarg($home) . ' gpg --batch --list-secret-keys 2>/dev/null'));
        $signer->discard();
        self::assertDirectoryDoesNotExist($home);
    }
}
