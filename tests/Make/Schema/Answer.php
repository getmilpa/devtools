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

namespace Milpa\DevTools\Tests\Make\Schema;

/** What an app answered, with the ways a test reads a page. */
final readonly class Answer
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public string $type,
        public string $location,
        public array $headers,
        public string $body,
    ) {
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        return json_decode($this->body, true, flags: \JSON_THROW_ON_ERROR);
    }

    /** The text a person reads, without the markup. */
    public function text(): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $this->page()->textContent));
    }

    /** @return list<string> the headings of the list, in order */
    public function headings(): array
    {
        return array_map(static fn (\DOMElement $cell): string => trim($cell->textContent), $this->find('//thead//th'));
    }

    /**
     * Every field of the form by name: `type`, `value`, and its attributes.
     *
     * @return array<string, array<string, string>>
     */
    public function fields(): array
    {
        $fields = [];
        foreach ($this->find('//form//input | //form//textarea | //form//select') as $field) {
            $attributes = ['type' => $field->nodeName, 'value' => ''];
            if ($field->nodeName === 'textarea') {
                // A browser drops one line break after the tag; this parser does not.
                $attributes['value'] = (string) preg_replace('/\A\n/', '', $field->textContent);
            }
            foreach ($field->attributes as $attribute) {
                $attributes[$attribute->nodeName] = $attribute->nodeValue ?? '';
            }
            if ($field->nodeName === 'select') {
                foreach ($this->find('.//option[@selected]', $field) as $option) {
                    $attributes['value'] = $option->getAttribute('value');
                }
            }
            $fields[$attributes['name'] ?? ''] = $attributes;
        }

        return $fields;
    }

    /**
     * What a browser would send if the person changed only `$changes`: the untouched fields go as the page has them.
     *
     * @param array<string, string> $changes
     *
     * @return array<string, string>
     */
    public function filled(array $changes = []): array
    {
        $sent = [];
        foreach ($this->fields() as $name => $field) {
            if ($field['type'] === 'checkbox' && !isset($field['checked'])) {
                $sent[$name] = '0';
            } elseif (!isset($field['disabled'])) {
                $sent[$name] = $field['value'];
            }
        }

        return [...$sent, ...$changes];
    }

    /** @return list<\DOMElement> */
    public function find(string $query, ?\DOMElement $in = null): array
    {
        $page = $in?->ownerDocument ?? $this->page();
        $found = (new \DOMXPath($page))->query($query, $in);

        return $found === false ? [] : array_values(array_filter(iterator_to_array($found), static fn (\DOMNode $node): bool => $node instanceof \DOMElement));
    }

    private function page(): \DOMDocument
    {
        $page = new \DOMDocument();
        libxml_use_internal_errors(true);
        $page->loadHTML('<?xml encoding="UTF-8">' . $this->body);
        libxml_clear_errors();

        return $page;
    }
}
