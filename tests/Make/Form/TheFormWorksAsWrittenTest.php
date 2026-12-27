<?php

/**
 * This file is part of Milpa DevTools — the generate-verify-inspect developer loop of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/devtools
 */

declare(strict_types=1);

namespace Milpa\DevTools\Tests\Make\Form;

use Milpa\DevTools\Tests\Make\Schema\Answer;
use Milpa\DevTools\Tests\Make\Schema\SchemaApp;
use PHPUnit\Framework\TestCase;

/**
 * `make what=form` hands over a page somebody can use, with nothing left to fill in. Each request here is a new process
 * of the app it wrote, as in production, and the operation behind the page is called as the terminal calls it.
 */
final class TheFormWorksAsWrittenTest extends TestCase
{
    private const string LOCAL = 'http://127.0.0.1:8000';

    private const array ANA = ['name' => 'Ana', 'email' => 'ana@example.com', 'message' => 'Hello'];

    public function testAPersonFillsItInAndItIsKept(): void
    {
        $app = $this->contacts();

        $page = $app->visit('GET', '/contacts', ['host' => self::LOCAL, 'actor' => null]);

        self::assertSame(200, $page->status);
        self::assertStringStartsWith('<!doctype html>', $page->body);
        self::assertStringContainsString('<title>Inquiry</title>', $page->body);
        self::assertStringContainsString('<link rel="stylesheet" href="/contacts.css">', $page->body);
        self::assertNoInlineCode($page);
        $css = $app->visit('GET', '/contacts.css', ['host' => self::LOCAL, 'actor' => null]);
        self::assertSame(200, $css->status);
        self::assertSame('text/css; charset=utf-8', $css->type);
        self::assertStringContainsString('button[type="submit"]', $css->body);
        self::assertArrayNotHasKey('Set-Cookie', $css->headers, 'the public stylesheet must never set a session cookie');
        $generatedSource = $app->read('Controllers/InquiryFormController.php');
        self::assertDoesNotMatchRegularExpression("#['\"]/design#", $generatedSource, 'design URLs must be derived rather than hardcoded');
        self::assertDoesNotMatchRegularExpression('#[\'"][^\'"]*milpa-app-icon\.svg#', $generatedSource);
        $fields = $page->fields();
        self::assertSame(['_csrf', 'name', 'email', 'message'], array_keys($fields));
        self::assertSame(['text', '80', '1'], [$fields['name']['type'], $fields['name']['maxlength'], $fields['name']['minlength']]);
        self::assertSame(['email', '160'], [$fields['email']['type'], $fields['email']['maxlength']]);
        self::assertSame(['textarea', '2000'], [$fields['message']['type'], $fields['message']['maxlength']]);
        self::assertNotSame('', $fields['_csrf']['value']);

        $sent = $this->send($app, $page, self::ANA);

        self::assertSame(201, $sent->status);
        self::assertSame('text/html; charset=utf-8', $sent->type);
        self::assertStringContainsString('<link rel="stylesheet" href="/contacts.css">', $sent->body);
        self::assertStringContainsString('#1.', $sent->text());
        self::assertStringContainsString('<p><a href="/contacts">Submit another</a></p>', $sent->body);
        self::assertNoInlineCode($sent);
        self::assertSame([1 => ['id' => 1, ...self::ANA]], $this->kept($app));

        $second = $this->send($app, $page, ['name' => 'Beto', 'email' => 'beto@example.com', 'message' => 'Hi']);
        self::assertStringContainsString('#2.', $second->text());
        foreach (['Ana', 'ana@example.com', 'Beto'] as $private) {
            self::assertStringNotContainsString($private, $second->body, 'a public page shows nobody what was sent');
            self::assertStringNotContainsString($private, $app->visit('GET', '/contacts', ['host' => self::LOCAL])->body);
        }
    }

    public function testWithoutTheTokenOfThePageNothingIsKept(): void
    {
        $app = $this->contacts();
        $page = $app->visit('GET', '/contacts', ['host' => self::LOCAL]);

        $stranger = $app->visit('POST', '/contacts', ['host' => self::LOCAL, 'form' => self::ANA]);
        self::assertSame([403, 'csrf_missing_session'], [$stranger->status, $stranger->json()['error']]);

        $forged = $app->visit('POST', '/contacts', ['host' => self::LOCAL, 'form' => self::ANA + ['_csrf' => 'made up'], 'cookies' => $this->cookies($page)]);
        self::assertSame([403, 'csrf_token_mismatch'], [$forged->status, $forged->json()['error']]);
        self::assertSame([], $this->kept($app));
    }

    public function testWhatIsWrongIsSaidBesideItsFieldAndNothingIsLost(): void
    {
        $app = $this->contacts();
        $page = $app->visit('GET', '/contacts', ['host' => self::LOCAL]);

        $answer = $this->send($app, $page, ['name' => '"><script>alert(1)</script>', 'email' => 'not an address', 'message' => '']);

        self::assertSame(422, $answer->status);
        self::assertStringContainsString('<link rel="stylesheet" href="/contacts.css">', $answer->body);
        self::assertCount(2, $answer->find('//p[@role="alert"]'));
        self::assertSame('"><script>alert(1)</script>', $answer->fields()['name']['value']);
        self::assertSame('not an address', $answer->fields()['email']['value']);
        self::assertSame('true', $answer->fields()['email']['aria-invalid']);
        self::assertNoInlineCode($answer);
        self::assertSame([], $this->kept($app));

        $corrected = $this->send($app, $answer, self::ANA, $this->cookies($page));
        self::assertSame(201, $corrected->status, 'the page with the errors can be sent again');
    }

    /** The cookie goes without `Secure` to http on this machine alone, or curl and some browsers would lose the session. */
    public function testTheSessionSurvivesOnThisMachineAndStaysSecureElsewhere(): void
    {
        $app = $this->contacts();
        foreach (['http://localhost:8000' => false, self::LOCAL => false, 'https://localhost' => true, 'http://shop.test' => true, 'https://shop.test' => true] as $host => $secure) {
            $cookie = $app->visit('GET', '/contacts', ['host' => $host])->headers['Set-Cookie'];
            self::assertStringStartsWith('milpa_form_session=', $cookie);
            self::assertStringContainsString('; HttpOnly', $cookie);
            self::assertSame($secure, str_contains($cookie, '; Secure'), $host);
        }
    }

    /** One operation, not a page and something that looks like it: what the terminal saves is the row the page saves. */
    public function testTheTerminalAndMcpRunTheOperationOfThePage(): void
    {
        $app = $this->contacts();
        $this->send($app, $app->visit('GET', '/contacts', ['host' => self::LOCAL]), self::ANA);

        ['operation' => $operation, 'effects' => $effects, 'result' => $result] = $app->call('contacts:submit_inquiry', ['name' => 'Beto', 'email' => 'beto@example.com', 'message' => 'Hi', 'id' => 1]);

        self::assertSame(['ok' => true, 'id' => 2, 'item' => ['id' => 2, 'name' => 'Beto', 'email' => 'beto@example.com', 'message' => 'Hi']], $result);
        self::assertSame(['Ana', 'Beto'], array_column($this->kept($app), 'name'), 'and an id of the caller overwrites nothing');
        self::assertSame(['contacts:write'], $operation['scopes']);
        self::assertSame(['cli', 'tui', 'mcp'], $operation['surfaces']);
        self::assertTrue($operation['mutating']);
        self::assertSame(['persistent', 'none', 'manual_recovery', 'write_as_user', 'data'], [$effects['mutation'], $effects['externality'], $effects['reversibility'], $effects['authority'], $effects['subject']]);
        self::assertSame([
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80],
                'email' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 160, 'format' => 'email'],
                'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
            ],
            'required' => ['name', 'email', 'message'],
            'additionalProperties' => false,
        ], $operation['inputSchema']);
    }

    public function testEveryTypeHasItsInputAndAnOptionalOneLeftEmptyIsNull(): void
    {
        $required = 'title:string, body:text, seats:int, views:bigint, open:bool, ratio:float, price:decimal:8,2, day:date, starts_at:datetime, mood:enum:Mood(calm,so-so), work_email:string';
        $app = $this->app('Events', 'Event', ['fields' => $required . ', ' . preg_replace('/(^|, )(\w+)/', '$1?maybe_$2', str_replace('Mood(calm,so-so)', 'Mood', $required))]);

        $schema = $app->call('events:submit_event', $values = [
            'title' => 'Fair', 'body' => 'Long', 'seats' => 3, 'views' => 4, 'open' => true, 'ratio' => 0.5, 'price' => 12.5,
            'day' => '2026-01-31', 'starts_at' => '2026-01-31T09:00:00Z', 'mood' => 'so-so', 'work_email' => 'a@example.com',
        ])['operation']['inputSchema'];
        self::assertSame([
            'title' => ['type' => 'string', 'minLength' => 1],
            'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
            'seats' => ['type' => 'integer'],
            'views' => ['type' => 'integer'],
            'open' => ['type' => 'boolean'],
            'ratio' => ['type' => 'number'],
            'price' => ['type' => 'number'],
            'day' => ['type' => 'string', 'format' => 'date'],
            'starts_at' => ['type' => 'string', 'description' => 'Starts at (like 2026-01-31T09:00:00Z)', 'format' => 'date-time'],
            'mood' => ['type' => 'string', 'enum' => ['calm', 'so-so']],
            'work_email' => ['type' => 'string', 'minLength' => 1, 'format' => 'email'],
        ], \array_slice($schema['properties'], 0, 11));
        self::assertSame(array_keys($values), $schema['required']);
        self::assertSame(['type' => 'string', 'nullable' => true, 'enum' => ['', 'calm', 'so-so']], $schema['properties']['maybe_mood']);
        self::assertSame(['type' => 'string', 'nullable' => true, 'maxLength' => 2000], $schema['properties']['maybe_body']);

        $page = $app->visit('GET', '/events', ['host' => self::LOCAL]);
        self::assertSame(
            ['title' => 'text', 'body' => 'textarea', 'seats' => 'number', 'open' => 'checkbox', 'price' => 'number', 'day' => 'date', 'starts_at' => 'text', 'mood' => 'select', 'work_email' => 'email', 'maybe_day' => 'date', 'maybe_mood' => 'select'],
            array_intersect_key(array_column($page->fields(), 'type', 'name'), array_flip(['title', 'body', 'seats', 'open', 'price', 'day', 'starts_at', 'mood', 'work_email', 'maybe_day', 'maybe_mood'])),
        );
        self::assertSame(422, $this->send($app, $page, ['mood' => 'furious'] + array_map('strval', $values))->status);

        // What a browser sends of a page nobody finished: every text input, and no checkbox.
        $sent = $this->send($app, $page, ['open' => null, 'maybe_open' => null] + array_map('strval', $values));
        self::assertSame(201, $sent->status, $sent->body);
        $row = $this->kept($app)[2];
        self::assertSame(['so-so', '12.5', false, '2026-01-31'], [$row['mood'], $row['price'], $row['open'], substr($row['day'], 0, 10)]);
        unset($row['maybe_open']);
        self::assertSame([], array_filter($row, static fn (mixed $value, string $name): bool => str_starts_with($name, 'maybe_') && $value !== null, \ARRAY_FILTER_USE_BOTH));
    }

    /** A choice is not an address, whatever its field is called: `daily` is not one, and it is what the page offers. */
    public function testAChoiceNamedLikeAnAddressIsStillAChoice(): void
    {
        $app = $this->app('Desk', 'Alert', ['fields' => 'notify_email:enum:Freq(daily,weekly), work_email:string']);

        $schema = $app->call('desk:submit_alert', ['notify_email' => 'daily', 'work_email' => 'a@example.com'])['operation']['inputSchema']['properties'];
        self::assertSame(['type' => 'string', 'enum' => ['daily', 'weekly']], $schema['notify_email']);
        self::assertSame('email', $schema['work_email']['format'], 'the control: a text that says it is one, is');

        $sent = $this->send($app, $app->visit('GET', '/alerts', ['host' => self::LOCAL]), ['notify_email' => 'weekly', 'work_email' => 'a@example.com'], uri: '/alerts');
        self::assertSame(201, $sent->status, $sent->body);
    }

    /** What somebody wrote reaches the page and the row as it was written, quotes, backslashes and braces included. */
    public function testWhatIsDeclaredIsNotReadAsCode(): void
    {
        $said = "Pay {{required}} in {{currency}}, it's a \\ or '\\'";
        $app = $this->app('Desk', 'Payment', ['fields' => "name:string, size:enum:Size(big\\,it's,'\\')", 'description' => $said]);

        $operation = $app->call('desk:submit_payment', ['name' => 'Ana', 'size' => "it's"])['operation'];
        self::assertSame($said, $operation['description']);
        self::assertSame(['name', 'size'], $operation['inputSchema']['required']);
        self::assertSame(['big\\', "it's", "'\\'"], $operation['inputSchema']['properties']['size']['enum']);

        $sent = $this->send($app, $app->visit('GET', '/payments', ['host' => self::LOCAL]), ['name' => 'Ana', 'size' => 'big\\'], uri: '/payments');
        self::assertSame(201, $sent->status, $sent->body);
        self::assertSame(["it's", 'big\\'], array_column($this->kept($app, 'payments'), 'size'));
    }

    /** Names a file already uses for something else: the plugin's own, and a class the form imports. */
    public function testAnEntityMayBeNamedLikeItsPluginOrLikeAnImport(): void
    {
        foreach ([['Contact', 'Contact', 'contacts'], ['Desk', 'Subject', 'subjects'], ['Roads', 'Route', 'routes']] as [$plugin, $name, $table]) {
            $app = $this->app($plugin, $name, ['fields' => 'name:string']);
            $sent = $this->send($app, $app->visit('GET', "/{$table}", ['host' => self::LOCAL]), ['name' => 'Ana'], uri: "/{$table}");
            self::assertSame(201, $sent->status, $sent->body);
            self::assertSame([1 => ['id' => 1, 'name' => 'Ana']], $this->kept($app, $table));
        }
    }

    /** When a house exposes HelloPlugin + DesignTokens, icon and design stylesheets are derived from its prefix. */
    public function testDerivesDesignUrlsFromHelloPluginAndDesignTokensWhenPresent(): void
    {
        $app = $this->contacts();
        mkdir($app->root . '/src/Plugins/HelloPlugin', 0o777, true);
        file_put_contents(
            $app->root . '/src/Plugins/HelloPlugin/HelloPlugin.php',
            "<?php\ndeclare(strict_types=1);\nnamespace App\\Plugins\\HelloPlugin {\n"
            . "    final class HelloPlugin { public static function designPrefix(): string { return '/custom-brand'; } }\n"
            . "}\nnamespace Milpa\\Live\\Support {\n"
            . "    final class DesignTokens {\n"
            . "        public const string FONTS = 'fonts';\n"
            . "        public const string TOKENS = 'tokens';\n"
            . "        public const string APP_ICON = 'icon';\n"
            . "        /** @return array<string, string> */\n"
            . "        public static function urls(string \$prefix): array {\n"
            . "            return [self::FONTS => \$prefix . '/fonts.css', self::TOKENS => \$prefix . '/tokens.css', self::APP_ICON => \$prefix . '/icon.svg'];\n"
            . "        }\n"
            . "    }\n"
            . "}\n",
        );

        $page = $app->visit('GET', '/contacts', ['host' => self::LOCAL, 'actor' => null]);
        $invalid = $this->send($app, $page, ['name' => '', 'email' => 'bad', 'message' => '']);
        $saved = $this->send($app, $page, self::ANA);

        foreach ([$page, $invalid, $saved] as $response) {
            self::assertStringContainsString('<link rel="icon" type="image/svg+xml" href="/custom-brand/icon.svg">', $response->body);
            self::assertStringContainsString('<link rel="stylesheet" href="/custom-brand/fonts.css">', $response->body);
            self::assertStringContainsString('<link rel="stylesheet" href="/custom-brand/tokens.css">', $response->body);
            self::assertStringContainsString('<link rel="stylesheet" href="/contacts.css">', $response->body);
        }
    }

    private function contacts(): SchemaApp
    {
        return $this->app('Contacts', 'Inquiry', ['fields' => 'name:string:80, email:string:160, message:text', 'route' => '/contacts', 'table' => 'contacts']);
    }

    /**
     * @param non-empty-string     $plugin
     * @param array<string, mixed> $more
     */
    private function app(string $plugin, string $name, array $more): SchemaApp
    {
        $app = new SchemaApp($plugin, 'SELECT 1');
        $made = $app->make($name, $more['table'] ?? strtolower($name) . 's', ['what' => 'form', ...$more]);
        self::assertTrue($made['ok'], (string) json_encode($made));
        self::assertSame(['created', 'created', 'created'], \array_slice(array_column($made['files'], 'action'), 0, 3));

        return $app;
    }

    /**
     * What a browser sends of `$page` once the person wrote `$values`; null unticks a box.
     *
     * @param array<string, ?string>     $values
     * @param array<string, string>|null $cookies
     */
    private function send(SchemaApp $app, Answer $page, array $values, ?array $cookies = null, string $uri = ''): Answer
    {
        $action = $page->find('//form')[0]->getAttribute('action');
        self::assertContains($uri, ['', $action]);

        return $app->visit('POST', $action, [
            'host' => self::LOCAL,
            'form' => array_filter([...$page->filled(), ...$values], static fn (?string $value): bool => $value !== null),
            'cookies' => $cookies ?? $this->cookies($page),
        ]);
    }

    /** @return array<string, string> the cookies a client keeps from an answer that came over http from this machine */
    private function cookies(Answer $page): array
    {
        self::assertStringNotContainsString('; Secure', $page->headers['Set-Cookie']);
        [$name, $value] = explode('=', explode(';', $page->headers['Set-Cookie'])[0], 2);

        return [$name => $value];
    }

    /** @return array<int, array<string, mixed>> the rows by id */
    private function kept(SchemaApp $app, ?string $table = null): array
    {
        $files = $table !== null ? ["{$app->root}/var/{$table}.json"] : (glob("{$app->root}/var/*.json") ?: []);
        $rows = $files === [] ? [] : array_values(json_decode((string) file_get_contents($files[0]), true, flags: \JSON_THROW_ON_ERROR));

        return array_column($rows, null, 'id');
    }

    /** Nothing a `script-src 'self'; style-src 'self'` policy would block. */
    private static function assertNoInlineCode(Answer $page): void
    {
        self::assertSame([], $page->find('//script | //style | //*[@style] | //*[@*[starts-with(name(), "on")]]'));
    }
}
