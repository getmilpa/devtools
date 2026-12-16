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

use Milpa\DevTools\Make\Generators\OperationGenerator;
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
 * which the ceiling refused before any code judge could inspect it. Bound accepted content at
 * 8 KiB, measured in bytes, and let the SAME syntax, linkage and behavior gates decide whether
 * a complete body can land. Transport truncation remains a gateway failure, not a size diagnosis.
 *
 * Larger bodies use `mode=start` and `mode=append`, each within the same byte ceiling. These
 * write unverified staging only; `mode=finish` judges the whole assembly through the single-shot
 * gate. A partial file never claims verification or replaces the live scaffold.
 */
final class ImplementHandler
{
    /** Maximum bytes of inline content per single-shot, start or append call (8 KiB). */
    public const MAX_INLINE_BYTES = 8192;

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
    private const MODES = ['start', 'append', 'amend', 'reset', 'finish'];

    /** Bare PHP identifier or namespace-qualified class name (no slash or traversal). */
    private const CLASS_NAME_PATTERN = '/^(?:\\\\?[A-Za-z_][A-Za-z0-9_]*)(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/';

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

        // A bare PHP identifier or namespace-qualified class (e.g. <Subdir>\<Class>): anything path-shaped is refused before touching disk.
        if (preg_match(self::CLASS_NAME_PATTERN, $class) !== 1) {
            return ['ok' => false, 'error' => "«{$class}» is not a class name — use a bare identifier or namespace-qualified class (e.g. <Subdir>\\<Class>), no paths"];
        }
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $plugin) !== 1) {
            return ['ok' => false, 'error' => "«{$plugin}» is not a plugin directory name"];
        }
        if ($mode !== null && !\in_array($mode, self::MODES, true)) {
            return [
                'ok' => false,
                'error' => 'unknown mode — omit it to land the complete file in one call, or land in parts: '
                    . 'mode=start, then mode=append per section, optionally mode=amend to repair staging, '
                    . 'mode=reset to restore staging from live PHP, then mode=finish',
            ];
        }

        if ($mode === 'amend') {
            $error = StagingAmendment::validate($input);
            if ($error !== null) {
                return ['ok' => false, 'error' => $error];
            }
        } elseif (array_key_exists('edits', $input) || array_key_exists('expected_sha256', $input)) {
            return ['ok' => false, 'error' => '`edits` and `expected_sha256` require mode=amend; no arguments were applied'];
        }

        // `content` is a per-mode obligation, not a schema-wide one: finish assembles what start and
        // append already landed, while reset copies the live file. Content on either would be ignored.
        if (($mode === 'finish' && $content !== '') || ($mode === 'reset' && array_key_exists('content', $input))) {
            return [
                'ok' => false,
                'error' => "mode={$mode} takes no `content` — " . ($mode === 'finish'
                    ? 'sections travel with mode=append; finish verifies and judges what the parts assembled'
                    : 'reset copies the current live PHP into staging'),
            ];
        }
        if (!\in_array($mode, ['finish', 'amend', 'reset'], true) && $content === '') {
            return [
                'ok' => false,
                'error' => $mode === null
                    ? 'nothing to land: `content` is the complete PHP file'
                    : "nothing to land: mode={$mode} carries one section of the file in `content`",
            ];
        }

        // Bound decoded input before any write; transport validity is already decided upstream.
        if ($mode !== 'finish' && \strlen($content) > self::MAX_INLINE_BYTES) {
            if ($mode === null) {
                return [
                    'ok' => false,
                    'error' => 'refused: `content` is ' . \strlen($content) . ' bytes, over MAX_INLINE_BYTES ('
                        . self::MAX_INLINE_BYTES . '). '
                        . 'Write it in parts: mode=start with the file header and first section, mode=append for '
                        . 'each next section (each at or below the cap), mode=finish to verify and judge.',
                ];
            }

            return [
                'ok' => false,
                'error' => 'refused: this section is ' . \strlen($content) . ' bytes, over MAX_INLINE_BYTES ('
                    . self::MAX_INLINE_BYTES . ') — split it into smaller sections, each at or below the cap',
            ];
        }

        $root = rtrim($this->roots->resolve(), '/');
        if (!is_dir($root . '/src/Plugins/' . $plugin)) {
            return ['ok' => false, 'error' => "this app has no plugin «{$plugin}» under src/Plugins"];
        }

        $resolved = self::resolveScaffold($root, $plugin, $class);
        if ($resolved['ambiguous'] !== []) {
            return ['ok' => false, 'error' => self::ambiguous($plugin, $class, $resolved['ambiguous'])];
        }
        $file = $resolved['file'];
        if ($file === null) {
            if (\in_array($mode, ['append', 'amend', 'reset', 'finish'], true)) {
                return [
                    'ok' => false,
                    'error' => "nothing to {$mode}: no scaffold declares class «{$class}» in plugin «{$plugin}» — "
                        . 'scaffold it with `make`, then land the first section with mode=start',
                ];
            }

            return ['ok' => false, 'error' => self::unscaffolded($plugin, $class, 'filling')];
        }

        // The staging sibling: a partial writes HERE, never to the live scaffold the app boots.
        $staging = $file . self::STAGING_SUFFIX;

        if ($mode === 'amend') {
            return StagingAmendment::apply($root, $file, $input);
        }

        if ($mode === 'reset') {
            if (is_link($file) || !is_file($file)) {
                return ['ok' => false, 'error' => 'reset requires a regular live PHP file inside its plugin tree'];
            }
            if (is_link($staging)) {
                return ['ok' => false, 'error' => 'reset refuses a symlink staging file'];
            }
            $live = file_get_contents($file);
            if ($live === false || !$this->stageAtomically($staging, $live, $file)) {
                return ['ok' => false, 'error' => "could not reset staging from live PHP at {$file}"];
            }

            return [
                'ok' => true,
                'file' => substr($file, \strlen($root) + 1),
                'staging' => substr($staging, \strlen($root) + 1),
                'sha256' => hash('sha256', $live),
                'partial' => 'reset staging to an exact copy of live PHP — nothing verified, nothing judged; '
                    . 'live PHP is untouched. Apply this staged change through the host promotion flow, '
                    . 'then mode=amend can make bounded edits and mode=finish verifies and judges them.',
            ];
        }

        // append and finish assemble what an EARLIER start opened — the scaffold existing is no
        // longer enough, the staging file must exist. Its absence teaches mode=start first.
        if (($mode === 'append' || $mode === 'finish') && !is_file($staging)) {
            return [
                'ok' => false,
                'error' => "nothing to {$mode}: no staged work for class «{$class}» in plugin «{$plugin}» — "
                    . 'open the file with mode=start, which writes the first section beside the scaffold',
            ];
        }

        // ── The partial writes: they land at STAGING, unjudged, and the live scaffold stays byte ──
        // ── for byte what `make` left — a mid-authoring boot loads valid PHP, never a partial. ────
        //
        // The results carry no `verified` key and no postcondition a caller could quote as green —
        // the work-protocol doctrine: a claimable green from a partial would be a lie wearing keys.
        if ($mode === 'start') {
            // Truncate any stale staging: mode=start always opens a fresh assembly.
            if (file_put_contents($staging, $content) === false) {
                return ['ok' => false, 'error' => "could not open staging beside {$file}"];
            }

            return [
                'ok' => true,
                'file' => substr($file, \strlen($root) + 1),
                'staging' => substr($staging, \strlen($root) + 1),
                'sha256' => hash_file('sha256', $staging),
                'partial' => 'started (staged, nothing live) — nothing verified, nothing judged: a partial file '
                    . 'is not valid PHP, and the live scaffold stays untouched. Send each next section with '
                    . 'mode=append (each at or below ' . self::MAX_INLINE_BYTES
                    . ' bytes), then mode=finish to verify, judge, and publish.',
            ];
        }
        if ($mode === 'append') {
            if (file_put_contents($staging, $content, \FILE_APPEND) === false) {
                return ['ok' => false, 'error' => "could not append to staging beside {$file}"];
            }

            return [
                'ok' => true,
                'file' => substr($file, \strlen($root) + 1),
                'staging' => substr($staging, \strlen($root) + 1),
                'sha256' => hash_file('sha256', $staging),
                'partial' => 'appended verbatim to staging — nothing verified, nothing judged, live scaffold '
                    . 'untouched. More sections go through mode=append; mode=finish verifies, judges, and '
                    . 'publishes the assembled file.',
            ];
        }

        // finish: the assembly is READ FROM STAGING (never the still-scaffold live file), judged
        // through the SAME landing gate a single-shot passes. Only a GREEN assembly is published —
        // atomically over the live file — and its staging deleted. On RED the live file is still the
        // untouched scaffold and the staging is KEPT, so the caller can append a fix and finish again;
        // the red assembly never reaches a bootable file. Two doors, one landing gate.
        if ($mode === 'finish') {
            $result = $this->land($root, $file, $plugin, self::shortClassName($class), (string) file_get_contents($staging));
            if (($result['ok'] ?? false) === true) {
                @unlink($staging);
            }

            return $result;
        }

        // Single-shot: the content lands directly (no staging) through the same gate, published atomically.
        return $this->land($root, $file, $plugin, self::shortClassName($class), $content);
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
        if (array_key_exists('source', $input)) {
            return ['ok' => false, 'error' => 'Recorded sources require a compatible host runtime; this handler only edits the current file.'];
        }
        $plugin = \is_string($input['plugin'] ?? null) ? trim($input['plugin']) : '';
        $class = \is_string($input['class'] ?? null) ? trim($input['class']) : '';
        $edits = $input['edits'] ?? null;
        if (!\is_array($edits) || !array_is_list($edits) || $edits === []) {
            return ['ok' => false, 'error' => 'nothing to edit: `edits` is a nonempty list of {find, replace} pairs'];
        }
        $bytes = 0;
        foreach ($edits as $edit) {
            if (!\is_array($edit) || !\is_string($edit['find'] ?? null) || $edit['find'] === ''
                || !\is_string($edit['replace'] ?? null)) {
                return ['ok' => false, 'error' => 'each edit requires a nonempty string `find` and a string `replace` (empty means deletion)'];
            }
            $bytes += \strlen($edit['find']) + \strlen($edit['replace']);
            if ($bytes > self::MAX_INLINE_BYTES) {
                return ['ok' => false, 'error' => 'refused: total find + replace bytes exceed MAX_INLINE_BYTES ('
                    . self::MAX_INLINE_BYTES . '); split the edits into smaller calls'];
            }
        }
        if (preg_match(self::CLASS_NAME_PATTERN, $class) !== 1 || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $plugin) !== 1) {
            return ['ok' => false, 'error' => 'plugin must be a bare identifier and class a bare or namespace-qualified identifier (e.g. <Subdir>\\<Class>), no paths'];
        }
        $root = rtrim($this->roots->resolve(), '/');
        // The same file `implement` would land on: a plugin's class, or its test. A judge is edited like
        // any class — an edit that could not see it sent the caller to `make`, which refuses a file that
        // exists (greenhouse evidence/1081 D2, decisions/0571).
        $resolved = self::resolveScaffold($root, $plugin, $class);
        if ($resolved['ambiguous'] !== []) {
            return ['ok' => false, 'error' => self::ambiguous($plugin, $class, $resolved['ambiguous'])];
        }
        $file = $resolved['file'];
        if ($file === null) {
            return ['ok' => false, 'error' => self::unscaffolded($plugin, $class, 'editing')];
        }
        $edited = EditPairs::apply((string) file_get_contents($file), $edits);
        if (!$edited['ok']) {
            return $edited;
        }
        $landed = $this->land($root, $file, $plugin, self::shortClassName($class), $edited['content']);
        return ($landed['ok'] ?? false) === true ? [...$landed, 'edits_applied' => $edited['edits_applied']] : $landed;
    }

    /**
     * The one landing gate for inline content, a finished assembly or a current-file edit.
     * Everything verifies (syntax, strict_types, class, namespace, static
     * conformance, the class's own test), or nothing lands; a green assembly is PUBLISHED ATOMICALLY
     * (temp file + rename — a crash never leaves the live file half-written) and a red one leaves the
     * live file byte for byte the scaffold it was.
     *
     * @return array<string, mixed>
     */
    private function land(string $root, string $file, string $plugin, string $class, string $content): array
    {
        if (!str_contains($content, 'declare(strict_types=1)')) {
            return ['ok' => false, 'error' => 'refused: every PHP file in this house declares strict_types=1'];
        }

        if (preg_match('/\b(?:class|interface|trait|enum)\s+' . preg_quote($class, '/') . '\b/', $content) !== 1) {
            return ['ok' => false, 'error' => "refused: the content does not declare «{$class}» — a landing that renames its class leaves a file that lies"];
        }

        // The namespace is a FACT of the file's location — the system owns it, the author does not
        // guess it. If the content declares a different namespace (or none), the system RESOLVES it to
        // the location-dictated one instead of refusing: the class name is the author's intent (kept and
        // checked above); the namespace is derived, so a file that would «land unloadable» is made
        // loadable, not rejected. An agent should never re-guess what the system already knows.
        $submitted = hash('sha256', $content);
        $expected = ImplementationBody::namespaceFor(substr($file, \strlen($root) + 1));
        $content = ImplementationBody::normalize($content, substr($file, \strlen($root) + 1));
        if (preg_match('/^namespace\s+' . preg_quote($expected, '/') . '\s*;/m', $content) !== 1) {
            return ['ok' => false, 'error' => "could not resolve this file's namespace to `{$expected}` — is the opening `<?php` well-formed?"];
        }

        $preserved = $this->regularFileHash($file);
        $staged = tempnam(sys_get_temp_dir(), 'milpa-implement-');
        if ($staged === false) {
            return ['ok' => false, 'error' => 'could not stage the content for verification'];
        }

        try {
            if (file_put_contents($staged, $content) !== strlen($content)) {
                return ['ok' => false, 'error' => 'could not stage the content for verification'];
            }
            $judged = file_get_contents($staged);
            if ($judged !== $content) {
                return ['ok' => false, 'error' => 'the staged proposal changed before verification'];
            }
            $finding = SyntaxFinding::inspect($judged);
            if ($finding !== null) {
                $stable = $this->regularFileHash($staged) === hash('sha256', $judged);
                $unchanged = is_string($preserved) && $this->regularFileHash($file) === $preserved;
                return [
                    'ok' => false,
                    'error' => 'refused: syntax error in the proposal for ' . substr($file, strlen($root) + 1)
                        . ' on line ' . $finding['line'] . ': ' . $finding['message']
                        . ($unchanged ? '; destination preserved, proposal never installed' : '; destination preservation could not be verified')
                        . SyntaxFinding::shown($judged, $finding),
                    'diagnostic' => [
                        'schema' => 'milpa.authoring-diagnostic/v1',
                        'phase' => 'syntax',
                        'subject' => substr($file, strlen($root) + 1),
                        'submitted_sha256' => $submitted,
                        'judged_sha256' => hash('sha256', $judged),
                        'preserved_sha256' => $preserved,
                        'stable_subject' => $stable,
                        'candidate_installed' => false,
                        'destination_preserved' => $unchanged,
                        'result' => $finding,
                    ],
                ];
            }
            exec('php -l ' . escapeshellarg($staged) . ' 2>&1', $lines, $code);
            if ($code !== 0) {
                // The diagnostic travels whole — it is what the model corrects from. The temp path
                // inside it would only mislead, so it is renamed to the file it was meant for.
                $detail = str_replace($staged, $file, implode("\n", $lines));
                // …and so do the builder's own lines where the check names one (greenhouse evidence/1162).
                $named = SyntaxFinding::lineNamedIn($detail);

                return ['ok' => false, 'error' => "refused: syntax or compilation check failed (exit {$code}):\n{$detail}"
                    . ($named === null ? '' : SyntaxFinding::shownAt($judged, $named))];
            }
        } finally {
            @unlink($staged);
        }

        // ── Static conformance, when the app ships an analyzer ───────────────────────────────────
        //
        // The candidate is placed IN PLACE — analysis and the behavioral test see linkage (does the
        // interface exist, do the signatures match, does the class DO what its test demands) only
        // through the app's autoloader, which a staged temp file does not have. The placement and
        // every restore go through publishAtomically (temp file + rename): the assembly is always
        // COMPLETE and either the good scaffold or the finished candidate is on disk — never a
        // half-written file, on any crash. The original is held in memory and, on any finding,
        // restored byte for byte, so the guarantee is «atomically restored to the scaffold».
        // Guarantee a PSR-12 trailing newline on PHP type declarations whose closing brace sits at EOF
        // (prevents single_blank_line_at_eof diffs on model-authored files, greenhouse decisions/0650).
        if (!str_ends_with($content, "\n") && preg_match('/\}\s*\z/', $content) === 1) {
            $content .= "\n";
        }

        $previous = (string) file_get_contents($file);
        if (!$this->publishAtomically($file, $content)) {
            return ['ok' => false, 'error' => "verified clean but could not write {$file}"];
        }

        $analyzer = $this->analyzer ?? $this->defaultAnalyzer($root);
        if ($analyzer !== null) {
            // PHPStan's configuration note goes to stderr; it must not corrupt its JSON report.
            $stderr = tempnam(sys_get_temp_dir(), 'milpa-analysis-');
            $findings = [];
            $verdict = -1;
            $detail = 'could not capture static analysis';
            if ($stderr !== false) {
                try {
                    exec($analyzer . ' ' . escapeshellarg($file) . ' 2>' . escapeshellarg($stderr), $findings, $verdict);
                    $detail = implode("\n", $findings) . "\n" . (string) file_get_contents($stderr);
                } finally {
                    @unlink($stderr);
                }
            }
            if ($verdict !== 0) {
                return $this->staticRejection($root, $file, $previous, $submitted, hash('sha256', $content), $verdict, implode("\n", $findings), $detail);
            }
        }

        // ── The behavioral judge: the class's own test, when one declares what it must DO ────────
        //
        // Except when the landed class IS a judge: running a test against the shell it exists to
        // fail would make TDD's red unlandable — the judge lands first, and runs when its subject
        // lands. It never judges itself.
        if (str_starts_with($file, $root . '/tests/')) {
            return [
                'ok' => true,
                'file' => substr($file, \strlen($root) + 1),
                'class' => $expected . '\\' . $class,
                'verified' => 'syntax, strict_types, class, namespace'
                    . ($analyzer !== null ? ' and static conformance' : ' — static analysis unavailable in this app')
                    . '; this class IS a judge — it runs when its subject lands',
            ];
        }

        // ── Construction: a class a route names is built the way the request builds it ──────────
        //
        // Measured on Rod's first live run (evidence/1071): a controller asking for an interface
        // nobody registered passed every judge above and turned `GET /blog` into a 500. The house
        // builds a controller with `$container->get()`; that act, in a booted copy, is the judge.
        $constructionNote = '';
        $built = $this->construction->probe($root, $expected . '\\' . $class);
        if (isset($built['unjudged'])) {
            $constructionNote = '; construction unjudged — ' . $built['unjudged'];
        } elseif (($built['built'] ?? null) === true) {
            $constructionNote = ', construction (' . implode(' and ', $built['routes'] ?? []) . ' builds it through the container)';
        } elseif (($built['built'] ?? null) === false) {
            $stable = hash_file('sha256', $file) === hash('sha256', $content);
            $restored = $this->publishAtomically($file, $previous)
                && hash_file('sha256', $file) === hash('sha256', $previous);

            return [
                'ok' => false,
                'error' => ConstructionProbe::refusal($plugin, $class, $built['routes'] ?? [], $built['error'] ?? '', $built['unresolvable'] ?? []),
                'diagnostic' => [
                    'schema' => 'milpa.authoring-diagnostic/v1',
                    'phase' => 'container',
                    'subject' => substr($file, \strlen($root) + 1),
                    'submitted_sha256' => $submitted,
                    'judged_sha256' => hash('sha256', $content),
                    'restored_sha256' => hash('sha256', $previous),
                    'stable_subject' => $stable,
                    'rolled_back' => $restored,
                    'result' => [
                        'routes' => $built['routes'] ?? [],
                        'error' => $built['error'] ?? '',
                        'unresolvable' => $built['unresolvable'] ?? [],
                    ],
                ],
            ];
        }

        // ── Collaborators: what an operation's run() works through is handed the way a call hands it ──
        //
        // Measured on a real resident's run (greenhouse evidence/1154): an operation scaffolded with no entity
        // and written against `RepositoryInterface` passed every judge above and answered «is not registered in
        // the container» at its first call. The house resolves what `run()` takes through the entry that lists
        // the operation in its plugin; that act, in a booted copy and without running `run()`, is the judge.
        $asked = $built['operation'] ?? null;
        if ($asked !== null && !$asked['handed']) {
            $stable = hash_file('sha256', $file) === hash('sha256', $content);
            $restored = $this->publishAtomically($file, $previous)
                && hash_file('sha256', $file) === hash('sha256', $previous);
            $marker = '/Plugins/' . $plugin . '/';
            $pluginDir = substr($file, 0, (int) strpos($file, $marker)) . rtrim($marker, '/');

            return [
                'ok' => false,
                'error' => ConstructionProbe::unhanded($pluginDir, $plugin, $class, $expected . '\\' . $class, $asked['name'], $asked['unhanded']),
                'diagnostic' => [
                    'schema' => 'milpa.authoring-diagnostic/v1',
                    'phase' => 'collaborators',
                    'subject' => substr($file, \strlen($root) + 1),
                    'submitted_sha256' => $submitted,
                    'judged_sha256' => hash('sha256', $content),
                    'restored_sha256' => hash('sha256', $previous),
                    'stable_subject' => $stable,
                    'rolled_back' => $restored,
                    'result' => ['operation' => $asked['name'], 'unhanded' => $asked['unhanded']],
                ],
            ];
        }
        if ($asked !== null) {
            $constructionNote .= ', collaborators (' . $asked['name'] . ': run() is handed what it works through)';
        } elseif (!isset($built['unjudged']) && str_contains($content, '#[Operation(')) {
            // A silent gap reads as covered: an operation the booted house does not offer — its plugin is not
            // registered yet, or does not list it — cannot be asked, and that is said.
            $constructionNote .= '; what run() works through unjudged — no operation the booted house offers is this class'
                . ' (its plugin is not registered, or does not list it)';
        }

        $verdictNote = '; behavior unjudged — no test declares what this class must do';
        $testFile = $this->testFor($root, $plugin, $class);
        if ($testFile !== null) {
            $runner = $this->behaviorRunner ?? $this->defaultBehaviorRunner($root);
            if ($runner === null) {
                $verdictNote = '; behavior unjudged — a test exists but this app ships no phpunit';
            } else {
                $judged = hash_file('sha256', $file);
                $selectorHash = hash_file('sha256', $testFile);
                exec($runner . ' ' . escapeshellarg($testFile) . ' 2>&1', $verdictLines, $verdictCode);
                $stable = $judged === hash('sha256', $content)
                    && $judged === hash_file('sha256', $file)
                    && $selectorHash === hash_file('sha256', $testFile);
                if ($verdictCode !== 0) {
                    $restored = $this->publishAtomically($file, $previous)
                        && hash_file('sha256', $file) === hash('sha256', $previous);
                    $fullVerdict = implode("\n", $verdictLines);
                    $tail = self::behaviorExcerpt($verdictLines);

                    // A RED JUDGE IS NOT ALWAYS ABOUT THE BODY (greenhouse evidence/1156): a judge runs over the house
                    // as it is, and a scaffold the judge calls answers `ok: false` whatever this body does. The
                    // house wrote those scaffolds and can read that they are unfilled, so the refusal names them.
                    $scaffolds = self::scaffoldsNamedBy($root, $plugin, $class, (string) file_get_contents($testFile));
                    $placeholderHint = str_contains($fullVerdict, 'testDeclareWhatItMustDo')
                        ? "\nHint: " . basename($testFile, '.php') . ' still contains the untouched placeholder testDeclareWhatItMustDo; replace it with real assertions via implement before editing ' . $class . '.'
                        : '';

                    return [
                        'ok' => false,
                        'error' => 'refused: the class\'s own test judges this behavior red — '
                            . basename($testFile, '.php') . " said:\n{$tail}"
                            . self::overScaffolds($plugin, $class, basename($testFile, '.php'), $scaffolds)
                            . $placeholderHint,
                        // This is a judgment of the transient proposal, never a positive verification.
                        // Missing counts, timeouts and changed subjects cannot earn diagnostic credit.
                        'diagnostic' => [
                            'schema' => 'milpa.authoring-diagnostic/v1',
                            'phase' => 'behavior',
                            'subject' => substr($file, \strlen($root) + 1),
                            'submitted_sha256' => $submitted,
                            'judged_sha256' => $judged,
                            'restored_sha256' => hash('sha256', $previous),
                            'selector' => substr($testFile, \strlen($root) + 1),
                            'selector_sha256' => $selectorHash,
                            'stable_subject' => $stable,
                            'rolled_back' => $restored,
                            'result' => ['exit' => $verdictCode, ...PhpUnitSummary::counts($fullVerdict)],
                            'scaffolds' => $scaffolds,
                        ],
                    ];
                }
                $verdictNote = ', behavior (' . basename($testFile, '.php') . ' green)';
            }
        }

        return [
            'ok' => true,
            'file' => substr($file, \strlen($root) + 1),
            'class' => $expected . '\\' . $class,
            'verified' => 'syntax, strict_types, class, namespace'
                . ($analyzer !== null ? ' and static conformance' : ' — static analysis unavailable in this app')
                . $constructionNote
                . $verdictNote,
        ];
    }

    /** Observe the current regular file, without reusing a cached file type. */
    private function regularFileHash(string $file): string|false
    {
        clearstatcache(true, $file);
        return is_file($file) && !is_link($file) ? hash_file('sha256', $file) : false;
    }

    /**
     * Land `$content` on `$file` ATOMICALLY: a sibling temp file carries the bytes, then a single
     * rename swaps it in. rename(2) is atomic on POSIX within one filesystem — which is why the temp
     * lives in the target's OWN directory, never sys_get_temp_dir (a cross-device rename would fail).
     * A crash mid-write corrupts only the temp; the live file is always either its whole prior
     * content or the whole new content, never a truncate-then-write half. This is the ONLY writer of
     * the live source in the landing gate — both the publish and every restore go through it.
     *
     * The temp inherits the target's file mode before the swap, so a rename (which carries the temp's
     * own inode and perms) leaves the published file with the scaffold's mode — the durability is
     * invisible past the bytes, never a source silently narrowed from 0644 to tempnam's 0600.
     */
    private function publishAtomically(string $file, string $content): bool
    {
        $temp = @tempnam(\dirname($file), '.milpa-land-');
        if ($temp === false) {
            return false;
        }
        $mode = @fileperms($file);
        if (@file_put_contents($temp, $content) === false
            || ($mode !== false && !@chmod($temp, $mode & 0o777))
            || !@rename($temp, $file)) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    /** Replace staging atomically with exact live bytes and the live file's permissions. */
    private function stageAtomically(string $staging, string $content, string $live): bool
    {
        $temp = @tempnam(\dirname($staging), '.milpa-reset-');
        if ($temp === false) {
            return false;
        }
        $mode = @fileperms($live);
        if (@file_put_contents($temp, $content) !== \strlen($content)
            || ($mode !== false && !@chmod($temp, $mode & 0o777))
            || !@rename($temp, $staging)) {
            @unlink($temp);

            return false;
        }

        return hash_file('sha256', $staging) === hash('sha256', $content);
    }

    /**
     * The other operations of the plugin that are still scaffolds and that the judge names — by their class, or by
     * the operation they declare. The class being landed is the proposal, never its own obstacle.
     *
     * @return list<string>
     */
    private static function scaffoldsNamedBy(string $root, string $plugin, string $class, string $judge): array
    {
        $dir = $root . '/src/Plugins/' . $plugin;
        $named = [];
        foreach (OperationGenerator::unfilledIn($dir) as $scaffold) {
            if ($scaffold === $class) {
                continue;
            }
            $declares = preg_match(
                "/#\\[Operation\\(name: '([^']+)'/",
                (string) file_get_contents($dir . '/Operations/' . $scaffold . '.php'),
                $name,
            ) === 1 ? $name[1] : null;
            if (preg_match('/(?<![A-Za-z0-9_])' . preg_quote($scaffold, '/') . '(?![A-Za-z0-9_])/', $judge) === 1
                || ($declares !== null && str_contains($judge, $declares))) {
                $named[] = $scaffold;
            }
        }

        return $named;
    }

    /**
     * What a red judge is told when it names scaffolds: that they are, and the order that gets past them.
     *
     * @param list<string> $scaffolds
     */
    private static function overScaffolds(string $plugin, string $class, string $judge, array $scaffolds): string
    {
        if ($scaffolds === []) {
            return '';
        }
        $one = \count($scaffolds) === 1;

        return "\n{$judge} names " . implode(', ', $scaffolds) . ', and in this copy of the house '
            . ($one ? 'it is still a scaffold: its run() answers' : 'they are still scaffolds: their run() answers')
            . " «not implemented», and no judge goes green over that. Whatever else this body needs, in this order:\n"
            . "1. implement plugin={$plugin} class={$scaffolds[0]}, and promote it"
            . ($one ? '.' : '; then the same for ' . implode(', ', \array_slice($scaffolds, 1)) . '.') . "\n"
            . "2. Then send this same implement plugin={$plugin} class={$class} again.";
    }

    /** The class's behavioral test under `tests/Plugins/<plugin>/`, or `null` when none declares it. */
    private function testFor(string $root, string $plugin, string $class): ?string
    {
        $tree = $root . '/tests/Plugins/' . $plugin;
        if (!is_dir($tree)) {
            return null;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->getFilename() === $class . 'Test.php') {
                return $entry->getPathname();
            }
        }

        return null;
    }

    /** The runner this app ships, or `null` — and `null` is SAID in the result, never silent. */
    private function defaultBehaviorRunner(string $root): ?string
    {
        $phpunit = $root . '/vendor/bin/phpunit';

        return is_file($phpunit) ? 'timeout 120 ' . escapeshellarg($phpunit) : null;
    }

    /**
     * The analyzer this app ships, or `null` — and `null` is SAID in the result, never silent.
     *
     * Level 6 and a 60s ceiling (greenhouse decisions/0648): rules on linkage, generic repository
     * typing, argument/return type safety, and undefined properties before code lands in a trial,
     * while a hung analyzer must not hang the agent's turn.
     */
    private function defaultAnalyzer(string $root): ?string
    {
        $phpstan = $root . '/vendor/bin/phpstan';
        $autoload = $root . '/vendor/autoload.php';
        if (!is_file($phpstan) || !is_file($autoload)) {
            return null;
        }

        return 'timeout 60 ' . escapeshellarg($phpstan)
            . ' analyse --level=6 --no-progress --error-format=json --autoload-file=' . escapeshellarg($autoload);
    }

    /** Restore every static rejection; only a complete, stable rule report earns a receipt.
     * @return array<string, mixed>
     */
    private function staticRejection(string $root, string $file, string $previous, string $submitted, string $judged, int $exit, string $json, string $detail): array
    {
        clearstatcache(true, $file);
        $stable = is_file($file) && !is_link($file) && hash_file('sha256', $file) === $judged;
        $published = $this->publishAtomically($file, $previous);
        clearstatcache(true, $file);
        $restored = $published && is_file($file) && !is_link($file)
            && hash_file('sha256', $file) === hash('sha256', $previous);
        $subject = substr($file, \strlen($root) + 1);
        $findings = $exit === 1 ? StaticAnalysisFindings::fromJson($json, $file, $root) : null;
        $lines = $findings === null ? array_values(array_filter(explode("\n", $detail), static fn (string $line): bool => trim($line) !== ''))
            : array_map(static fn (array $finding): string => $subject . ':' . ($finding['line'] ?? '?') . ': ' . $finding['message'], $findings);
        $result = ['ok' => false, 'error' => ($restored
            ? 'refused: the content does not conform — static analysis said:'
            : 'refused: static analysis failed and the original file could not be restored; inspect the trial before continuing:')
            . "\n" . implode("\n", array_slice($lines, 0, 12))];
        if (!$restored || !$stable || $findings === null) {
            return $result;
        }
        $result['diagnostic'] = [
            'schema' => 'milpa.authoring-diagnostic/v1', 'phase' => 'static-analysis',
            'subject' => $subject, 'submitted_sha256' => $submitted, 'judged_sha256' => $judged,
            'restored_sha256' => hash('sha256', $previous), 'stable_subject' => true, 'rolled_back' => true,
            'result' => ['exit' => $exit, 'errors' => count($findings), 'findings' => $findings,
                'fingerprint' => StaticAnalysisFindings::fingerprint($findings)],
        ];
        return $result;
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
        if (preg_match(self::CLASS_NAME_PATTERN, $class) !== 1 || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $plugin) !== 1) {
            return ['file' => null, 'ambiguous' => []];
        }

        $root = rtrim($root, '/');
        $normalized = ltrim($class, '\\');
        $short = self::shortClassName($normalized);
        $qualified = str_contains($normalized, '\\');

        $matches = [];
        foreach (['/src/Plugins/', '/tests/Plugins/'] as $treePrefix) {
            $tree = $root . $treePrefix . $plugin;
            if (!is_dir($tree)) {
                continue;
            }
            $matches = [...$matches, ...self::filesFor($root, $tree, $normalized, $short, $qualified)];
        }

        if (\count($matches) === 1) {
            return ['file' => $matches[0]['path'], 'ambiguous' => []];
        }
        if (\count($matches) > 1) {
            $choices = array_values(array_unique(array_map(static fn (array $m): string => $m['label'], $matches)));
            sort($choices);

            return ['file' => null, 'ambiguous' => $choices];
        }

        return ['file' => null, 'ambiguous' => []];
    }

    /** What a caller is told when nothing declares the class: `make` is the only door that creates one. */
    public static function unscaffolded(string $plugin, string $class, string $act): string
    {
        return "no scaffold declares class «{$class}» in plugin «{$plugin}» — {$act} is not creating; scaffold it first with `make`";
    }

    /**
     * What a caller is told when a bare class name matches two or more files in the same plugin.
     *
     * @param list<string> $choices
     */
    private static function ambiguous(string $plugin, string $class, array $choices): string
    {
        return "class «{$class}» is ambiguous in plugin «{$plugin}» — pass a qualified name to pick one: "
            . implode(', ', $choices);
    }

    /** Short identifier of a bare or namespace-qualified class name. */
    private static function shortClassName(string $class): string
    {
        $trimmed = ltrim($class, '\\');
        $pos = strrpos($trimmed, '\\');

        return $pos === false ? $trimmed : substr($trimmed, $pos + 1);
    }

    /**
     * Every file inside `$tree` matching `$normalized` (bare short name, relative namespace suffix, or FQCN).
     *
     * @return list<array{path: string, label: string}>
     */
    private static function filesFor(string $root, string $tree, string $normalized, string $short, bool $qualified): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo || $entry->getFilename() !== $short . '.php') {
                continue;
            }
            $pathname = $entry->getPathname();
            $relToTree = ltrim(substr($pathname, \strlen($tree)), '/');
            $relClass = str_replace('/', '\\', substr($relToTree, 0, -4));
            $relFromRoot = substr($pathname, \strlen($root) + 1);
            $fqcn = ImplementationBody::namespaceFor($relFromRoot) . '\\' . $short;

            if (!$qualified) {
                $found[] = ['path' => $pathname, 'label' => $relClass];
                continue;
            }

            if ($relClass === $normalized || $fqcn === $normalized || str_ends_with($fqcn, '\\' . $normalized)) {
                $found[] = ['path' => $pathname, 'label' => $relClass];
            }
        }

        return $found;
    }

    /**
     * Extracts the diagnostic excerpt from a red behavioral PHPUnit run without discarding the
     * failing test name and exception message under deep stack traces (such as `TestApp::boot()`).
     *
     * @param list<string> $verdictLines
     */
    private static function behaviorExcerpt(array $verdictLines): string
    {
        $nonEmpty = array_values(array_filter(
            $verdictLines,
            static fn (string $l): bool => trim($l) !== '',
        ));
        if ($nonEmpty === []) {
            return '';
        }

        $start = null;
        foreach ($nonEmpty as $idx => $line) {
            if (preg_match('/^There (?:was|were) \d+ (?:error|errors|failure|failures):/', $line) === 1) {
                $start = $idx;
                break;
            }
        }

        if ($start !== null) {
            $slice = \array_slice($nonEmpty, $start);
            if (\count($slice) <= 24) {
                return implode("\n", $slice);
            }

            return implode("\n", [
                ...\array_slice($slice, 0, 18),
                '...',
                ...\array_slice($slice, -4),
            ]);
        }

        return implode("\n", \array_slice($nonEmpty, -24));
    }
}
