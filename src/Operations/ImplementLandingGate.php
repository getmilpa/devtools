<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */

declare(strict_types=1);

namespace Milpa\DevTools\Operations;

/**
 * The one judge for inline content, a finished assembly and a current-file edit.
 * Syntax is checked off the boot path. Linkage, construction and behavior need
 * the actual autoloader, so they run in place with one shared rollback path.
 *
 * @internal
 */
final readonly class ImplementLandingGate
{
    public function __construct(
        private ImplementStaging $target,
        private ?string $analyzer,
        private ?string $behaviorRunner,
        private ConstructionProbe $construction,
    ) {
    }

    /** Derive the namespace from the scaffold's location. The class name remains the author's intent.
     *
     * @return array<string,mixed>
     */
    public function land(string $content, VerifiedStagingLanding $step): array
    {
        $class = $this->target->class;
        if (!str_contains($content, 'declare(strict_types=1)')) {
            return ['ok' => false, 'error' => 'refused: every PHP file in this house declares strict_types=1'];
        }
        if (preg_match('/\b(?:class|interface|trait|enum)\s+' . preg_quote($class, '/') . '\b/', $content) !== 1) {
            return ['ok' => false, 'error' => "refused: the content does not declare «{$class}» — a landing that renames its class leaves a file that lies"];
        }

        $submitted = hash('sha256', $content);
        $expected = ImplementationBody::namespaceFor($this->target->relative);
        $content = ImplementationBody::normalize($content, $this->target->relative);
        if (preg_match('/^namespace\s+' . preg_quote($expected, '/') . '\s*;/m', $content) !== 1) {
            return ['ok' => false, 'error' => "could not resolve this file's namespace to `{$expected}` — is the opening `<?php` well-formed?"];
        }
        $refused = $this->syntax($content, $submitted);
        if ($refused !== null) {
            return $refused;
        }

        // Only the installed body gets the PSR-12 trailing newline (0650). Syntax receipts
        // describe exactly the proposal that reached the parser, before this final step.
        if (!str_ends_with($content, "\n") && preg_match('/\}\s*\z/', $content) === 1) {
            $content .= "\n";
        }
        $preflight = ImplementBehavior::preflight($this->target, $this->behaviorRunner);
        if (!$step->publish($content)) {
            return $step->abort("verified clean but could not write {$this->target->relative} safely");
        }
        $fqcn = $expected . '\\' . $class;
        try {
            $verdict = $this->judge($fqcn, $content, $preflight);
        } catch (\Throwable $error) {
            return $step->abort('verification failed: ' . $error->getMessage());
        }
        return is_string($verdict)
            ? ConstructorWiring::advise(
                $step->complete(['ok' => true, 'file' => $this->target->relative, 'class' => $fqcn, 'verified' => $verdict]),
                $this->target,
                $fqcn,
                $content,
            )
            : $this->reject($verdict, $step, $submitted, hash('sha256', $content));
    }

    /** Parse the exact staged bytes and run the compiler without installing an invalid class.
     *
     * @return array<string,mixed>|null
     */
    private function syntax(string $content, string $submitted): ?array
    {
        $preserved = $this->regularFileHash($this->target->file);
        $stream = tmpfile();
        if ($stream === false || ($staged = stream_get_meta_data($stream)['uri'] ?? null) === null) {
            return ['ok' => false, 'error' => 'could not stage the content for verification'];
        }
        try {
            if (fwrite($stream, $content) !== strlen($content) || !fflush($stream)) {
                return ['ok' => false, 'error' => 'could not stage the content for verification'];
            }
            if (file_get_contents($staged) !== $content) {
                return ['ok' => false, 'error' => 'the staged proposal changed before verification'];
            }
            $finding = SyntaxFinding::inspect($content);
            if ($finding !== null) {
                return $this->syntaxFailure($finding, $staged, $content, $submitted, $preserved);
            }
            exec('php -l ' . escapeshellarg($staged) . ' 2>&1', $lines, $code);
            if ($code === 0) {
                return null;
            }
            // Replace the misleading temporary name and include the author's line if known (1162).
            $detail = str_replace($staged, $this->target->file, implode("\n", $lines));
            $named = SyntaxFinding::lineNamedIn($detail);
            return ['ok' => false, 'error' => "refused: syntax or compilation check failed (exit {$code}):\n{$detail}"
                . ($named === null ? '' : SyntaxFinding::shownAt($content, $named))];
        } finally {
            fclose($stream);
        }
    }

    /** @param array{parser:string,message:string,line:int,fingerprint:string} $finding
     * @return array<string,mixed>
     */
    private function syntaxFailure(array $finding, string $staged, string $content, string $submitted, string|false $preserved): array
    {
        $unchanged = is_string($preserved) && $this->regularFileHash($this->target->file) === $preserved;
        return [
            'ok' => false,
            'error' => 'refused: syntax error in the proposal for ' . $this->target->relative
                . ' on line ' . $finding['line'] . ': ' . $finding['message']
                . ($unchanged ? '; destination preserved, proposal never installed' : '; destination preservation could not be verified')
                . SyntaxFinding::shown($content, $finding),
            'diagnostic' => [
                'schema' => 'milpa.authoring-diagnostic/v1', 'phase' => 'syntax', 'subject' => $this->target->relative,
                'submitted_sha256' => $submitted, 'judged_sha256' => hash('sha256', $content), 'preserved_sha256' => $preserved,
                'stable_subject' => $this->regularFileHash($staged) === hash('sha256', $content),
                'candidate_installed' => false, 'destination_preserved' => $unchanged, 'result' => $finding,
            ],
        ];
    }

    /** Observe the current regular file, without reusing a cached file type. */
    private function regularFileHash(string $file): string|false
    {
        clearstatcache(true, $file);
        return is_file($file) && !is_link($file) ? hash_file('sha256', $file) : false;
    }

    /** A test lands before its subject. Running it against the shell it is meant to fail would block TDD.
     *
     * @param array{stub: ?\Milpa\DevTools\Make\PlannedFile, baseline: ?PluginBehaviorBaseline} $preflight
     *
     * @return string|array<string,mixed>
     */
    private function judge(string $fqcn, string $content, array $preflight): string|array
    {
        $analyzer = $this->analyzer ?? $this->defaultAnalyzer($this->target->root);
        $static = $analyzer === null ? null : $this->analyze($analyzer);
        if ($static !== null) {
            return $static;
        }
        $verified = 'syntax, strict_types, class, namespace'
            . ($analyzer !== null ? ' and static conformance' : ' — static analysis unavailable in this app');
        if (str_starts_with($this->target->relative, 'tests/')) {
            return $verified . '; this class IS a judge — it runs when its subject lands';
        }
        $construction = $this->construct($fqcn, $content);
        if (is_array($construction)) {
            return $construction;
        }
        $behavior = ImplementBehavior::judge($this->target, $this->behaviorRunner, $content, $preflight['stub'], $preflight['baseline']);
        return is_string($behavior) ? $verified . $construction . $behavior : $behavior;
    }

    /** Keep stderr out of PHPStan's JSON report. Only a complete rule report earns a receipt.
     * @return array<string,mixed>|null
     */
    private function analyze(string $analyzer): ?array
    {
        $stderr = tmpfile();
        if ($stderr === false || ($stderrPath = stream_get_meta_data($stderr)['uri'] ?? null) === null) {
            return ['phase' => 'static-analysis', 'detail' => 'could not capture static analysis', 'result' => null];
        }
        try {
            $file = $this->target->file;
            exec($analyzer . ' ' . escapeshellarg($file) . ' 2>' . escapeshellarg($stderrPath), $output, $exit);
            if ($exit === 0) {
                return null;
            }
            $json = implode("\n", $output);
            $stderrContent = (string) stream_get_contents($stderr);
            $incomplete = str_contains($stderrContent, 'Result is incomplete because of severe errors');
            $findings = $exit === 1 && !$incomplete
                ? StaticAnalysisFindings::fromJson($json, $file, $this->target->root)
                : null;
            $lines = $findings === null
                ? array_values(array_filter(explode("\n", $json . "\n" . $stderrContent), static fn (string $line): bool => trim($line) !== ''))
                : array_map(fn (array $finding): string => $this->target->relative . ':' . ($finding['line'] ?? '?') . ': ' . $finding['message'], $findings);
            return [
                'phase' => 'static-analysis', 'detail' => implode("\n", array_slice($lines, 0, 12)),
                'result' => $findings === null ? null : [
                    'exit' => $exit, 'errors' => count($findings), 'findings' => $findings,
                    'fingerprint' => StaticAnalysisFindings::fingerprint($findings),
                ],
            ];
        } finally {
            fclose($stderr);
        }
    }

    /** Build the class through the container as the route would, without calling the operation (1071, 1154).
     *
     * @return string|array<string,mixed>
     */
    private function construct(string $fqcn, string $content): string|array
    {
        $built = $this->construction->probe($this->target->root, $fqcn);
        if (isset($built['declaration'])) {
            return self::declarationFailure($built['declaration']);
        }
        $note = '';
        if (isset($built['unjudged'])) {
            $note = '; construction unjudged — ' . $built['unjudged'];
        } elseif (($built['built'] ?? null) === true) {
            $note = ($built['routes'] ?? []) !== []
                ? ', construction (' . implode(' and ', $built['routes']) . ' builds it through the container)'
                : ', registration (' . (isset($built['service']) ? 'bare class string needs' : 'bare class strings need') . ' no constructor arguments; not built)';
        } elseif (($built['built'] ?? null) === false) {
            return $this->containerFailure($built);
        }
        return $this->collaborators($built, $fqcn, $content, $note);
    }

    /**
     * A declaration no contract can be derived from is a finding about source, like any other static one: the receipt
     * is that of a finding, so whoever reads it repairs the recorded proposal in place.
     *
     * @return array<string,mixed>
     */
    private static function declarationFailure(string $said): array
    {
        $findings = [['message' => $said, 'identifier' => 'milpa.operationDeclaration', 'line' => null]];
        return [
            'phase' => 'static-analysis',
            'error' => "refused: an operation is declared here in a way no contract can be derived from, and a house that lists it does not boot:\n" . $said,
            'result' => [
                'exit' => 1, 'errors' => 1, 'findings' => $findings,
                'fingerprint' => StaticAnalysisFindings::fingerprint($findings),
            ],
        ];
    }

    /** @param array{routes?: list<string>, error?: string, service?: string, target_class?: string, unresolvable?: list<array{parameter: string, type: string}>, controller?: string, failures?: list<array{controller: string, routes: list<string>, error: string, unresolvable: list<array{parameter: string, type: string}>}>, service_failures?: list<array{service: string, target_class?: string, id_is_type?: bool, origin?: string, error: string, unresolvable: list<array{parameter: string, type: string}>}>, shared_repositories?: list<string>, shared_repository_origins?: array<string, string>, controller_takes_repository?: bool, operation?: array{name: string, handed: bool, unhanded: list<array{type: string, error: string, parameter?: string}>}} $built
     * @return array<string,mixed>
     */
    private function containerFailure(array $built): array
    {
        return [
            'phase' => 'container',
            'error' => ConstructionProbe::refusalFor($this->target->plugin, $this->target->class, $built),
            'result' => array_intersect_key($built, ['routes' => true, 'error' => true, 'unresolvable' => true, 'controller' => true, 'service' => true, 'target_class' => true, 'failures' => true, 'service_failures' => true, 'shared_repositories' => true, 'shared_repository_origins' => true]),
        ];
    }

    /** Probe what run() is handed through its plugin entry. Name gaps the booted house could not judge.
     * @param array<string,mixed> $built
     *
     * @return string|array<string,mixed>
     */
    private function collaborators(array $built, string $fqcn, string $content, string $note): string|array
    {
        $asked = $built['operation'] ?? null;
        if ($asked === null) {
            return $note . (!isset($built['unjudged']) && str_contains($content, '#[Operation(')
                ? '; what run() works through unjudged — no operation the booted house offers is this class'
                    . ' (its plugin is not registered, or does not list it)' : '');
        }
        if ($asked['handed']) {
            return $note . ', collaborators (' . $asked['name'] . ': run() is handed what it works through)';
        }
        $plugin = $this->target->plugin;
        return [
            'phase' => 'collaborators',
            'error' => ConstructionProbe::unhanded($this->target->root . '/src/Plugins/' . $plugin, $plugin, $this->target->class, $fqcn, $asked['name'], $asked['unhanded']),
            'result' => ['operation' => $asked['name'], 'unhanded' => $asked['unhanded']],
        ];
    }

    /** A rejection reports the exact judgment, proposal and restoration, never a positive verification.
     *
     * @param array<string,mixed> $failure
     *
     * @return array<string,mixed>
     */
    private function reject(array $failure, VerifiedStagingLanding $step, string $submitted, string $judged): array
    {
        $stable = $step->current() && ($failure['stable'] ?? true);
        $restored = $step->restore();
        $error = self::rejectionMessage($failure, $restored);
        if (!$restored) {
            return ['ok' => false, 'error' => $error, 'restoration_incomplete' => true];
        }
        if (!$stable || ($failure['phase'] === 'static-analysis' && $failure['result'] === null)) {
            return ['ok' => false, 'error' => $error];
        }
        return [
            'ok' => false,
            'error' => $error,
            'diagnostic' => [
                'schema' => 'milpa.authoring-diagnostic/v1', 'phase' => $failure['phase'],
                'subject' => $this->target->relative, 'submitted_sha256' => $submitted,
                'judged_sha256' => $failure['judged'] ?? $judged, 'restored_sha256' => $step->live->sha256(),
                ...($failure['selector'] ?? []),
                'stable_subject' => $stable, 'rolled_back' => $restored, 'result' => $failure['result'],
                ...($failure['context'] ?? []),
            ],
        ];
    }

    /** @param array<string,mixed> $failure */
    private static function rejectionMessage(array $failure, bool $restored): string
    {
        return $failure['error'] ?? (($restored
            ? 'refused: the content does not conform — static analysis said:'
            : 'refused: static analysis failed and the original file could not be restored; inspect the trial before continuing:')
            . "\n" . $failure['detail']);
    }

    /**
     * Level 6 and a 60s ceiling (0648). Detect linkage, generic repository typing,
     * unsafe returns and undefined properties without hanging the agent's turn.
     */
    private function defaultAnalyzer(string $root): ?string
    {
        $phpstan = $root . '/vendor/bin/phpstan';
        $autoload = $root . '/vendor/autoload.php';
        return is_file($phpstan) && is_file($autoload)
            ? 'timeout 60 ' . escapeshellarg($phpstan)
                . ' analyse --level=6 --no-progress --error-format=json --autoload-file=' . escapeshellarg($autoload)
            : null;
    }
}
