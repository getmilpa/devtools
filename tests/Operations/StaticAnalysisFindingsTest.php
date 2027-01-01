<?php

/** Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency */
declare(strict_types=1);

namespace Milpa\DevTools\Tests\Operations;

use Milpa\DevTools\Operations\StaticAnalysisFindings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Incomplete or foreign reports cannot manufacture an attributed rule finding. */
final class StaticAnalysisFindingsTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function report(): array
    {
        return ['totals' => ['errors' => 0, 'file_errors' => 1], 'files' => ['/app/Subject.php' => [
            'errors' => 1, 'messages' => [['message' => 'Unknown contract in /app/Subject.php.',
                'identifier' => 'class.notFound', 'line' => 7, 'ignorable' => true]],
        ]], 'errors' => []];
    }

    public function testCanonicalInformationIgnoresLinesOrderDuplicatesAndWorkspacePrefix(): void
    {
        $findings = StaticAnalysisFindings::fromJson(json_encode(self::report(), JSON_THROW_ON_ERROR), '/app/Subject.php', '/app');
        self::assertSame([['message' => 'Unknown contract in Subject.php.', 'identifier' => 'class.notFound', 'line' => 7]], $findings);
        $other = str_replace('/app/', '/other/', json_encode(self::report(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        self::assertSame($findings, StaticAnalysisFindings::fromJson($other, '/other/Subject.php', '/other'));
        $first = $findings[0];
        $second = [...$first, 'message' => 'A different contract.'];
        $fingerprint = StaticAnalysisFindings::fingerprint([$first, $second]);
        self::assertNotNull($fingerprint);
        self::assertSame($fingerprint, StaticAnalysisFindings::fingerprint([$second, [...$first, 'line' => 900], $first]));
        self::assertSame(StaticAnalysisFindings::fingerprint([$first]), StaticAnalysisFindings::fingerprint([[...$first, 'line' => null]]));
        self::assertNotSame($fingerprint, StaticAnalysisFindings::fingerprint([$first]));
        self::assertNotSame(StaticAnalysisFindings::fingerprint([$first]), StaticAnalysisFindings::fingerprint([[...$first, 'identifier' => 'method.notFound']]));
    }

    public function testNonIgnorableRuleFindingsAreAttributedAlongsideIgnorableFindings(): void
    {
        $report = [
            'totals' => ['errors' => 0, 'file_errors' => 4],
            'files' => [
                '/app/Subject.php' => [
                    'errors' => 4,
                    'messages' => [
                        [
                            'message' => 'Non-abstract class Subject in /app/Subject.php contains abstract method missingMethod().',
                            'identifier' => 'method.abstract',
                            'line' => 5,
                            'ignorable' => false,
                        ],
                        [
                            'message' => 'Return type string of method Subject::handle() is not covariant with return type int.',
                            'identifier' => 'method.childReturnType',
                            'line' => 7,
                            'ignorable' => false,
                        ],
                        [
                            'message' => 'Parameter #1 $id (int) of method Subject::handle() is not contravariant with parameter #1 $id (string).',
                            'identifier' => 'method.childParameterType',
                            'line' => 7,
                            'ignorable' => false,
                        ],
                        [
                            'message' => 'Unknown contract in /app/Subject.php.',
                            'identifier' => 'class.notFound',
                            'line' => 9,
                            'ignorable' => true,
                        ],
                    ],
                ],
            ],
            'errors' => [],
        ];

        $findings = StaticAnalysisFindings::fromJson(json_encode($report, JSON_THROW_ON_ERROR), '/app/Subject.php', '/app');

        self::assertSame([
            [
                'message' => 'Non-abstract class Subject in Subject.php contains abstract method missingMethod().',
                'identifier' => 'method.abstract',
                'line' => 5,
            ],
            [
                'message' => 'Return type string of method Subject::handle() is not covariant with return type int.',
                'identifier' => 'method.childReturnType',
                'line' => 7,
            ],
            [
                'message' => 'Parameter #1 $id (int) of method Subject::handle() is not contravariant with parameter #1 $id (string).',
                'identifier' => 'method.childParameterType',
                'line' => 7,
            ],
            [
                'message' => 'Unknown contract in Subject.php.',
                'identifier' => 'class.notFound',
                'line' => 9,
            ],
        ], $findings);

        $fingerprint = StaticAnalysisFindings::fingerprint($findings);
        self::assertNotNull($fingerprint);
        self::assertSame(
            $fingerprint,
            StaticAnalysisFindings::fingerprint([
                $findings[3],
                [...$findings[0], 'line' => 42],
                $findings[2],
                [...$findings[1], 'line' => null],
            ]),
        );

        $onlyNonIgnorable = [
            'totals' => ['errors' => 0, 'file_errors' => 1],
            'files' => [
                '/app/Subject.php' => [
                    'errors' => 1,
                    'messages' => [
                        [
                            'message' => 'Non-abstract class Subject contains abstract method missingMethod().',
                            'identifier' => 'method.abstract',
                            'line' => 5,
                            'ignorable' => false,
                        ],
                    ],
                ],
            ],
            'errors' => [],
        ];

        $single = StaticAnalysisFindings::fromJson(json_encode($onlyNonIgnorable, JSON_THROW_ON_ERROR), '/app/Subject.php', '/app');
        self::assertSame([
            [
                'message' => 'Non-abstract class Subject contains abstract method missingMethod().',
                'identifier' => 'method.abstract',
                'line' => 5,
            ],
        ], $single);
        self::assertNotNull(StaticAnalysisFindings::fingerprint($single));
    }

    /** @return iterable<string, array{string}> */
    public static function badReports(): iterable
    {
        foreach (['', '{', 'null', '[]', '{"totals":'] as $index => $json) {
            yield 'invalid-json-' . $index => [$json];
        }
        $base = self::report();
        foreach (['errors' => ['Internal error'], 'files' => [], 'totals' => ['errors' => 1, 'file_errors' => 1]] as $field => $value) {
            yield $field => [json_encode([...$base, $field => $value], JSON_THROW_ON_ERROR)];
        }
        $missingErrors = $base;
        unset($missingErrors['errors']);
        yield 'missing-errors' => [json_encode($missingErrors, JSON_THROW_ON_ERROR)];
        $bad = $base;
        $bad['files']['/other.php'] = $bad['files']['/app/Subject.php'];
        yield 'multi-file' => [json_encode($bad, JSON_THROW_ON_ERROR)];
        $wrongFile = $base;
        $wrongFile['files'] = ['/other/Subject.php' => $base['files']['/app/Subject.php']];
        yield 'wrong-file-key' => [json_encode($wrongFile, JSON_THROW_ON_ERROR)];
        foreach ([0, '1', 2, null] as $index => $count) {
            $bad = $base;
            $bad['totals']['file_errors'] = $count;
            yield 'total-' . $index => [json_encode($bad, JSON_THROW_ON_ERROR)];
        }
        foreach ([null, ['errors' => 0, 'messages' => []], ['errors' => 1, 'messages' => []], ['errors' => 1, 'messages' => ['named' => []]], ['errors' => 2, 'messages' => $base['files']['/app/Subject.php']['messages']]] as $index => $file) {
            $bad = $base;
            $bad['files']['/app/Subject.php'] = $file;
            yield 'file-' . $index => [json_encode($bad, JSON_THROW_ON_ERROR)];
        }
        foreach ([null, 'true', 'false', 1, 0, []] as $index => $ignorable) {
            $bad = $base;
            $bad['files']['/app/Subject.php']['messages'][0]['ignorable'] = $ignorable;
            yield 'message-ignorable-non-bool-' . $index => [json_encode($bad, JSON_THROW_ON_ERROR)];
        }
        $missingIgnorable = $base;
        unset($missingIgnorable['files']['/app/Subject.php']['messages'][0]['ignorable']);
        yield 'missing-ignorable' => [json_encode($missingIgnorable, JSON_THROW_ON_ERROR)];
        foreach ([null, '', '   ', 123] as $index => $identifier) {
            $bad = $base;
            $bad['files']['/app/Subject.php']['messages'][0]['identifier'] = $identifier;
            yield 'message-identifier-invalid-' . $index => [json_encode($bad, JSON_THROW_ON_ERROR)];
        }
        foreach ([
            'phpstan.reflection',
            'phpstan.parse',
            'phpstan.internal',
            'phpstan.php',
            'phpstan.path',
            'phpstan.classNotFound',
            'phpstan.dumpType',
            'phpstan',
            'PHPStan.Reflection',
        ] as $index => $engineIdentifier) {
            $bad = $base;
            $bad['files']['/app/Subject.php']['messages'][0]['ignorable'] = false;
            $bad['files']['/app/Subject.php']['messages'][0]['identifier'] = $engineIdentifier;
            yield 'message-identifier-engine-' . $index => [json_encode($bad, JSON_THROW_ON_ERROR)];
        }
        $ignorableEngine = $base;
        $ignorableEngine['files']['/app/Subject.php']['messages'][0]['ignorable'] = true;
        $ignorableEngine['files']['/app/Subject.php']['messages'][0]['identifier'] = 'phpstan.internal';
        yield 'message-identifier-engine-ignorable' => [json_encode($ignorableEngine, JSON_THROW_ON_ERROR)];
        $missingIdentifier = $base;
        unset($missingIdentifier['files']['/app/Subject.php']['messages'][0]['identifier']);
        yield 'missing-identifier' => [json_encode($missingIdentifier, JSON_THROW_ON_ERROR)];
        foreach (['message' => 9, 'line-negative' => -1, 'line-zero' => 0] as $label => $value) {
            $bad = $base;
            $field = str_starts_with($label, 'line-') ? 'line' : $label;
            $bad['files']['/app/Subject.php']['messages'][0][$field] = $value;
            yield 'message-' . $label => [json_encode($bad, JSON_THROW_ON_ERROR)];
        }
        $emptyMessage = $base;
        $emptyMessage['files']['/app/Subject.php']['messages'][0]['message'] = '   ';
        yield 'empty-message' => [json_encode($emptyMessage, JSON_THROW_ON_ERROR)];
        $bad = $base;
        unset($bad['files']['/app/Subject.php']['messages'][0]['line']);
        yield 'missing-line' => [json_encode($bad, JSON_THROW_ON_ERROR)];
        $nonArrayMessage = $base;
        $nonArrayMessage['files']['/app/Subject.php']['messages'][0] = 'prose';
        yield 'non-array-message' => [json_encode($nonArrayMessage, JSON_THROW_ON_ERROR)];
    }

    #[DataProvider('badReports')]
    public function testIncompleteForeignAndInfrastructureReportsAreNotRuleFindings(string $json): void
    {
        self::assertNull(StaticAnalysisFindings::fromJson($json, '/app/Subject.php', '/app'));
    }

    public function testMalformedReceiptFindingsCannotBeFingerprinted(): void
    {
        $valid = ['message' => 'Unknown class.', 'identifier' => 'class.notFound', 'line' => 1];
        foreach ([null, [], 'prose', ['named' => $valid], [null], [[...$valid, 'extra' => true]],
            [[...$valid, 'message' => '']], [[...$valid, 'identifier' => ' ']], [[...$valid, 'line' => '1']],
            [[...$valid, 'message' => "\xff"]]] as $bad) {
            self::assertNull(StaticAnalysisFindings::fingerprint($bad));
        }
    }
}
