<?php

/**
 * This file is part of Milpa DevTools — the developer toolbox of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Operations;

use Milpa\DevTools\Support\RootResolver;

/**
 * Write the body of a class that `make` already scaffolded — through a gate, not around it.
 *
 * ── WHY THE UNIT IS A CLASS AND NOT A FILE PATH ──────────────────────────────────────────────────
 *
 * A generic file write is the ungovernable extreme: its target is a path nobody's request names,
 * the intent contract has nothing to compare, and its blast radius is the filesystem. A CLASS in a
 * plugin this app scaffolded is the governable unit: the target is a name the human's request can
 * carry (the intent contract applies, ADR-0044), and the path is DERIVED — searching only inside
 * `src/Plugins/<plugin>/` — so escaping the tree is impossible by construction, not by discipline.
 *
 * ── LANDING IS A POSTCONDITION, NOT A HOPE ───────────────────────────────────────────────────────
 *
 * Measured on three real sessions (long-session-three-arms.tsv): everything the catalogue cannot
 * express, the agent fakes with structure that LOOKS like the task. Raising the ceiling without a
 * gate would trade unfilled shells for broken files. So the content verifies BEFORE it lands — syntax
 * (`php -l` on a temp copy), strict types, the class it claims, the namespace its location
 * dictates — and on any failure the original survives byte for byte and the diagnostic travels
 * back, which is what a model corrects from.
 *
 * ── STATIC CONFORMANCE, MEASURED BEFORE IT WAS ADDED ─────────────────────────────────────────────
 *
 * The first real run (implement-first-landing.tsv) landed clean four times and still fataled three:
 * invented collaborators and a narrowed interface signature — linkage defects `php -l` cannot see.
 * Replayed against PHPStan level 0 with the app's autoloader, BOTH classes of failure were named
 * surgically in ~1s and the good landing passed in 0.8s. So when the app ships an analyzer, the
 * gate uses it: the candidate is analyzed IN PLACE — context needs the app's autoloader — and on
 * any finding the original is restored byte for byte. Level 0 on purpose: this gate rules on
 * linkage, not style; the app's own level belongs to its suite.
 *
 * ── THE BEHAVIORAL JUDGE: THE CLASS'S OWN TEST, INSIDE THE GATE ──────────────────────────────────
 *
 * Measured on a real session: a service landed conformant — syntax, interface, namespace clean —
 * while its solicitar() SIMULATED persistence in a comment. Linkage had a judge and the app suite
 * had one; behavior had none. The judge is never an LLM reading code (the substitute certificate
 * P-0001 took seven generations to kill) and never the agent grading itself (the prior that faked
 * the behavior would grade its fake): it is the test that already declares what the class must DO
 * — `tests/Plugins/<plugin>/<Class>Test.php` — executed as one more landing postcondition, red
 * restoring byte for byte. Without a test the landing still lands — Q-P19-R measured that
 * OBLIGATING a criterion made everything worse — but the result SAYS the behavior went unjudged: a
 * silent gap reads as covered, and that is how a simulated persistence ships wearing green.
 *
 * Running the class's test EXECUTES the written code, in a subprocess — the same risk class as the
 * `test` operation, accepted for the same reason and said here. Fuller isolation is ADR-0045's.
 *
 * ── THE CAP: BOUNDED INPUT AFTER TRANSPORT DECODING ─────────────────────────────────────────────
 *
 * Historical truncated tool calls led to a 4,000-byte ceiling. That cannot repair a transport
 * which has already decoded the arguments: greenhouse 0763 received a complete 7,854-byte body
 * which the ceiling refused before any code judge could inspect it. The 8 KiB that followed did the
 * same to complete bodies of 8,845, 11,661 and 13,270 bytes in real sessions, and each refusal cost
 * the whole generation. Bound accepted content at 32 KiB, measured in bytes, and let the SAME
 * syntax, linkage and behavior gates decide whether a complete body can land. Transport truncation
 * remains a gateway failure, not a size diagnosis.
 *
 * Larger bodies use `mode=start` and `mode=append`, each within the same byte ceiling. These
 * write unverified staging only; `mode=finish` judges the whole assembly through the single-shot
 * gate. A partial file never claims verification or replaces the live scaffold.
 */
final class ImplementHandler
{
    /** Maximum bytes of inline content per single-shot, start or append call, and of all edits in one call (32 KiB). */
    public const MAX_INLINE_BYTES = 32768;

    /**
     * Compatibility alias; this ceiling has always counted bytes, not Unicode characters.
     *
     * @deprecated Use MAX_INLINE_BYTES.
     */
    public const MAX_INLINE_CHARS = self::MAX_INLINE_BYTES;

    /**
     * The suffix of the staging sibling a parts author writes to, never the live scaffold.
     *
     * ── WHY A PARTIAL MUST NOT BE A BOOTABLE FILE ────────────────────────────────────────────────
     *
     * Measured live (greenhouse fixture series, run 12): mode=append wrote each section DIRECTLY to
     * the live plugin source the app registers and loads at boot. One append left an unclosed brace,
     * that half-written file was loaded at boot, and the WHOLE app died — the agent that had to
     * repair it included — inside a process that would no longer boot. So a partial lives BESIDE the
     * scaffold, at `<scaffold>.php<STAGING_SUFFIX>`, until finish validates and publishes it. The
     * suffix is appended AFTER `.php` (the path ends `.milpa-part`, not `.php`), so every autoloader
     * or glob that keys on the `*.php` extension is blind to it — the staging file can never be
     * mistaken for a source the app loads. The live scaffold stays valid and untouched through the
     * whole start→append authoring; only finish, having judged the assembly green, publishes it.
     */
    public const STAGING_SUFFIX = '.milpa-part';

    /** The modes of the parts door; absent means single-shot, today's behavior byte for byte. */
    private const MODES = ['start', 'append', 'amend', 'reset', 'discard', 'finish'];

    /** Bare PHP identifier or namespace-qualified class name (no slash or traversal). */
    private const CLASS_NAME_PATTERN = '/^(?:\\\\?[A-Za-z_][A-Za-z0-9_]*)(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/';

    /** Bare plugin directory identifier (no slashes or traversal). */
    private const PLUGIN_NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    /**
     * @param string|null       $analyzer       the static-analysis command, or `null` to derive it from
     *                                          the app (`vendor/bin/phpstan`, when present). Tests
     *                                          inject a seam here — a gate only verifiable against a
     *                                          running binary is a gate nobody verifies in practice
     * @param string|null       $behaviorRunner the command that runs one test file, or `null` to derive
     *                                          it (`vendor/bin/phpunit`, when present) — same seam, same
     *                                          reason
     * @param ConstructionProbe $construction   asks the booted house to build a routed class — the
     *                                          request's own act (greenhouse decisions/0541)
     */
    public function __construct(
        private readonly RootResolver $roots = new RootResolver(),
        private readonly ?string $analyzer = null,
        private readonly ?string $behaviorRunner = null,
        private readonly ConstructionProbe $construction = new ConstructionProbe(),
    ) {
    }

    /**
     * Land the complete body of one scaffolded class — or refuse with the diagnostic, original intact.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function handle(array $input): array
    {
        $plugin = \is_string($input['plugin'] ?? null) ? trim($input['plugin']) : '';
        $class = \is_string($input['class'] ?? null) ? trim($input['class']) : '';
        $content = \is_string($input['content'] ?? null) ? $input['content'] : '';
        $mode = $input['mode'] ?? null;

        $error = self::handleInputError($plugin, $class, $mode, $content, $input);
        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }
        $root = rtrim($this->roots->resolve(), '/');
        if (!is_dir($root . '/src/Plugins/' . $plugin)) {
            return ['ok' => false, 'error' => "this app has no plugin «{$plugin}» under src/Plugins"];
        }
        $target = ImplementStaging::resolve($root, $plugin, $class, $mode);
        if (is_array($target)) {
            return $target;
        }
        return $mode === 'amend'
            ? StagingAmendment::apply($target->root, $target->file, $input)
            : VerifiedStagingLanding::run($target, $mode, $input, fn (VerifiedStagingLanding $step): array => match ($mode) {
                null => $this->gate($target)->land($content, $step),
                'finish' => $this->gate($target)->land($step->stagedBytes(), $step),
                'discard' => $target->discard($step, $mode),
                default => $target->write($step, $mode, $content),
            });
    }

    /** Validate identifier syntax, mode, and per-mode payload before touching disk.
     * @param array<string, mixed> $input
     */
    private static function handleInputError(string $plugin, string $class, mixed $mode, string $content, array $input): ?string
    {
        return match (true) {
            preg_match(self::CLASS_NAME_PATTERN, $class) !== 1 => "«{$class}» is not a class name — use a bare identifier or namespace-qualified class (e.g. <Subdir>\\<Class>), no paths",
            preg_match(self::PLUGIN_NAME_PATTERN, $plugin) !== 1 => "«{$plugin}» is not a plugin directory name",
            $mode !== null && !\in_array($mode, self::MODES, true) => 'unknown mode — omit it to land the complete file in one call, or land in parts: '
                . 'mode=start, then mode=append per section, optionally mode=amend to repair staging, '
                . 'mode=reset to restore staging from live PHP, mode=discard to remove staging, then mode=finish',
            default => self::contentError($mode, $content, $input),
        };
    }

    /** Each mode defines which bytes are obligatory and which ones would be silently ignored.
     * @param array<string,mixed> $input
     */
    private static function contentError(?string $mode, string $content, array $input): ?string
    {
        if ($mode === 'amend') {
            return StagingAmendment::validate($input);
        }
        if (array_key_exists('edits', $input) || array_key_exists('expected_sha256', $input)) {
            return '`edits` and `expected_sha256` require mode=amend; no arguments were applied';
        }
        return match ($mode) {
            'finish' => $content === '' ? null : 'mode=finish takes no `content` — sections travel with mode=append; finish verifies and judges what the parts assembled',
            'reset' => array_key_exists('content', $input) ? 'mode=reset takes no `content` — reset copies the current live PHP into staging' : null,
            'discard' => array_key_exists('content', $input) ? 'mode=discard takes no `content` — discard removes the staged draft without modifying live PHP' : null,
            default => self::sectionError($content, $mode),
        };
    }

    /** Bound decoded input before opening any file. */
    private static function sectionError(string $content, ?string $mode): ?string
    {
        $bytes = strlen($content);
        return match (true) {
            $bytes === 0 => $mode === null
                ? 'nothing to land: `content` is the complete PHP file'
                : "nothing to land: mode={$mode} carries one section of the file in `content`",
            $bytes <= self::MAX_INLINE_BYTES => null,
            $mode === null => "refused: `content` is {$bytes} bytes, over MAX_INLINE_BYTES (" . self::MAX_INLINE_BYTES . '). '
                . 'Write it in parts: mode=start with the file header and first section, mode=append for '
                . 'each next section (each at or below the cap), mode=finish to verify and judge.',
            default => "refused: this section is {$bytes} bytes, over MAX_INLINE_BYTES (" . self::MAX_INLINE_BYTES
                . ') — split it into smaller sections, each at or below the cap',
        };
    }

    private function gate(ImplementStaging $target): ImplementLandingGate
    {
        return new ImplementLandingGate($target, $this->analyzer, $this->behaviorRunner, $this->construction);
    }

    /**
     * Apply bounded exact pairs to a current source file and use the same landing judge.
     *
     * The input limit counts the transmitted pairs, not the already-installed bytes. No public
     * input flag disables handle()'s inline ceiling, and existing multipart staging is untouched.
     * Recorded proposals retain their host-specific protocol; this entry reads the current file.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    public function edit(array $input): array
    {
        $plugin = \is_string($input['plugin'] ?? null) ? trim($input['plugin']) : '';
        $class = \is_string($input['class'] ?? null) ? trim($input['class']) : '';
        $validated = self::validatedEdits($plugin, $class, $input);
        if (\is_string($validated)) {
            return ['ok' => false, 'error' => $validated];
        }
        // The same file `implement` would land on: a plugin's class, or its test. A judge is edited like
        // any class — an edit that could not see it sent the caller to `make`, which refuses a file that
        // exists (greenhouse evidence/1081 D2, decisions/0571).
        $target = ImplementStaging::resolve(rtrim($this->roots->resolve(), '/'), $plugin, $class, 'edit');
        return is_array($target) ? $target : VerifiedStagingLanding::run($target, 'edit', $input, function (VerifiedStagingLanding $step) use ($validated, $target): array {
            $edited = EditPairs::apply($step->live->bytes, $validated);
            if (!$edited['ok']) {
                return $edited;
            }
            $landed = $this->gate($target)->land($edited['content'], $step);
            return $landed['ok'] ? [...$landed, 'edits_applied' => $edited['edits_applied']] : $landed;
        });
    }

    /** @param array<string, mixed> $input
     * @return string|list<array{find: string, replace: string}>
     */
    private static function validatedEdits(string $plugin, string $class, array $input): string|array
    {
        if (array_key_exists('source', $input)) {
            return 'Recorded sources require a compatible host runtime; this handler only edits the current file.';
        }
        $edits = $input['edits'] ?? null;
        if (!\is_array($edits) || !array_is_list($edits) || $edits === []) {
            return 'nothing to edit: `edits` is a nonempty list of {find, replace} pairs';
        }
        $bytes = 0;
        $pairs = [];
        foreach ($edits as $edit) {
            if (!\is_array($edit) || !\is_string($edit['find'] ?? null) || $edit['find'] === '' || !\is_string($edit['replace'] ?? null)) {
                return 'each edit requires a nonempty string `find` and a string `replace` (empty means deletion)';
            }
            $bytes += \strlen($edit['find']) + \strlen($edit['replace']);
            if ($bytes > self::MAX_INLINE_BYTES) {
                return 'refused: total find + replace bytes exceed MAX_INLINE_BYTES (' . self::MAX_INLINE_BYTES . '); split the edits into smaller calls';
            }
            $pairs[] = ['find' => $edit['find'], 'replace' => $edit['replace']];
        }
        return preg_match(self::CLASS_NAME_PATTERN, $class) !== 1 || preg_match(self::PLUGIN_NAME_PATTERN, $plugin) !== 1
            ? 'plugin must be a bare identifier and class a bare or namespace-qualified identifier (e.g. <Subdir>\\<Class>), no paths'
            : $pairs;
    }

    /**
     * The file `implement` and `edit` land a class on, or `null` when no scaffold declares it
     * (or when a bare short name is ambiguous across two files in the same plugin).
     *
     * The path is DERIVED, never received: the class is searched inside the plugin's own trees only — its
     * sources, then its tests. A judge is a class too, and the TDD flow depends on it landing through the
     * SAME gate before the body it will judge. Public so a host can know, before it asks a person to
     * confirm a call, that the call has nothing to land on.
     */
    public static function scaffold(string $root, string $plugin, string $class): ?string
    {
        return self::resolveScaffold($root, $plugin, $class)['file'];
    }

    /**
     * Resolve `$class` (bare or namespace-qualified) strictly within the plugin's source and test trees.
     *
     * When a bare short name matches multiple files inside the same plugin (for example both
     * `Entities/Cubo.php` and `Enums/Cubo.php`), resolution fails closed with the disambiguated names
     * instead of silently overwriting the first file the filesystem iterator happens to return.
     *
     * @return array{file: ?string, ambiguous: list<string>}
     */
    public static function resolveScaffold(string $root, string $plugin, string $class): array
    {
        if (preg_match(self::CLASS_NAME_PATTERN, $class) !== 1 || preg_match(self::PLUGIN_NAME_PATTERN, $plugin) !== 1) {
            return ['file' => null, 'ambiguous' => []];
        }

        $root = rtrim($root, '/');
        $normalized = ltrim($class, '\\');
        $short = basename(str_replace('\\', '/', $normalized));
        $matches = [];
        foreach (['/src/Plugins/', '/tests/Plugins/'] as $prefix) {
            foreach (ImplementStaging::named($root . $prefix . $plugin, $short) as $path => $label) {
                $namespace = ImplementationBody::namespaceFor(substr($path, strlen($root) + 1));
                // A full name, a qualified suffix and a bare class all end on a component boundary.
                if (str_ends_with('\\' . $namespace . '\\' . $short, '\\' . $normalized)) {
                    $matches[$path] = $label;
                }
            }
        }
        if (count($matches) === 1) {
            return ['file' => array_key_first($matches), 'ambiguous' => []];
        }
        $choices = array_values(array_unique($matches));
        sort($choices);
        return ['file' => null, 'ambiguous' => $choices];
    }

    /** What a caller is told when nothing declares the class: `make` is the only door that creates one. */
    public static function unscaffolded(string $plugin, string $class, string $act): string
    {
        return "no scaffold declares class «{$class}» in plugin «{$plugin}» — {$act} is not creating; scaffold it first with `make`";
    }
}
