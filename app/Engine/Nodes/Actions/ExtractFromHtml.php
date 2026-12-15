<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\ParentNode;
use DOMException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Picks values out of a page's HTML with CSS selectors, such as the text of
 * h1 or the href of a.next. With "Repeat for each" set to a selector such
 * as .product, each field is looked for inside each match, and the node
 * returns one item per match. A field with no selector reads the element
 * it is looked for in.
 *
 * Text is the element's text with runs of whitespace made one space. With
 * a base URL, links read from href, src, action, and poster are made
 * absolute.
 */
class ExtractFromHtml extends Node
{
    public const READ_TEXT = 'text';

    public const READ_HTML = 'html';

    public const READ_OUTER_HTML = 'outer_html';

    public const READ_ATTRIBUTE = 'attribute';

    /**
     * Attributes that hold a link, made absolute when there is a base URL.
     */
    public const LINK_ATTRIBUTES = ['href', 'src', 'action', 'poster'];

    public static function type(): string
    {
        return 'core.extract_html';
    }

    public function label(): string
    {
        return __('nodes.extract_html.extract_from_html');
    }

    public function description(): string
    {
        return __('nodes.extract_html.picks_values_out_of_html');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return __('nodes.compose.data');
    }

    public function icon(): string
    {
        return 'code-bracket';
    }

    public function inputs(): array
    {
        return [
            new Field('html', __('nodes.extract_html.html'), Field::TEXT, required: true, templated: true, description: __('nodes.extract_html.html_help')),
            ...static::extractionInputs(fieldsRequired: true),
            new Field('base_url', __('nodes.extract_html.base_url'), Field::TEXT, templated: true, description: __('nodes.extract_html.base_url_help')),
        ];
    }

    /**
     * The Repeat for each and Fields inputs, which the Browse node shares.
     *
     * @return list<Field>
     */
    public static function extractionInputs(bool $fieldsRequired): array
    {
        return [
            new Field('each', __('nodes.extract_html.repeat_for_each'), Field::TEXT, description: __('nodes.extract_html.repeat_for_each_help')),
            new Field('fields', __('nodes.map.fields'), Field::LIST, required: $fieldsRequired, description: __('nodes.extract_html.fields_help'), addLabel: __('nodes.extract_html.add_field'), fields: [
                new Field('name', __('common.name'), Field::TEXT, required: true),
                new Field('selector', __('nodes.extract_html.selector'), Field::TEXT, description: __('nodes.extract_html.selector_help')),
                new Field('read', __('nodes.extract_html.read'), Field::SELECT, default: self::READ_TEXT, options: [
                    self::READ_TEXT => __('nodes.extract_html.its_text'),
                    self::READ_HTML => __('nodes.extract_html.its_inner_html'),
                    self::READ_OUTER_HTML => __('nodes.extract_html.its_outer_html'),
                    self::READ_ATTRIBUTE => __('nodes.extract_html.an_attribute'),
                ]),
                new Field('attribute', __('nodes.extract_html.attribute'), Field::TEXT, required: true, description: __('nodes.extract_html.attribute_help'), visibleWhen: ['read' => self::READ_ATTRIBUTE]),
                new Field('all', __('nodes.extract_html.every_match'), Field::BOOLEAN, default: false, description: __('nodes.extract_html.every_match_help')),
            ]),
        ];
    }

    public function configProblems(array $config): array
    {
        $problems = [];
        $each = trim((string) ($config['each'] ?? ''));

        if ($each !== '' && ! static::isValidSelector($each)) {
            $problems[] = __('nodes.extract_html.repeat_selector_is_not_valid', ['selector' => $each]);
        }

        foreach ((array) ($config['fields'] ?? []) as $field) {
            $selector = trim((string) (is_array($field) ? ($field['selector'] ?? '') : ''));

            if ($selector !== '' && ! static::isValidSelector($selector)) {
                $problems[] = __('nodes.extract_html.field_selector_is_not_valid', ['name' => (string) ($field['name'] ?? ''), 'selector' => $selector]);
            }
        }

        return $problems;
    }

    public function outputs(array $config = []): array
    {
        return static::extractionOutputs($config);
    }

    /**
     * What extracting gives: the fields, or one item per match of Repeat
     * for each, and the page's text.
     *
     * @param  array<string, mixed>  $config
     * @return list<Output>
     */
    public static function extractionOutputs(array $config): array
    {
        if (trim((string) ($config['each'] ?? '')) !== '') {
            return [
                new Output('items', __('nodes.extract_html.one_item_per_match'), 'array'),
                new Output('count', __('nodes.map.how_many_items'), 'number'),
                new Output('text', __('nodes.extract_html.page_text'), 'string', __('nodes.extract_html.page_text_help')),
            ];
        }

        return [
            new Output('data', __('nodes.extract_html.the_fields'), 'object'),
            new Output('text', __('nodes.extract_html.page_text'), 'string', __('nodes.extract_html.page_text_help')),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $html = $context->input('html');

        if (! is_string($html)) {
            $type = is_array($html) ? (array_is_list($html) ? __('nodes.extract_html.a_list') : __('nodes.filter.an_object')) : get_debug_type($html);

            return NodeResult::fail(__('nodes.extract_html.html_is_not_text', ['type' => $type]), retryable: false);
        }

        try {
            return NodeResult::complete($this->extractFrom(
                $html,
                array_values(array_filter((array) $context->input('fields', []), 'is_array')),
                trim((string) $context->input('each', '')),
                trim((string) $context->input('base_url', '')),
            ));
        } catch (DOMException $error) {
            return NodeResult::fail($error->getMessage(), retryable: false);
        }
    }

    /**
     * The outputs {@see extractionOutputs()} names, picked out of $html.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array{data: array<string, mixed>, text: string}|array{items: list<array<string, mixed>>, count: int, text: string}
     *
     * @throws DOMException when a selector is not valid
     */
    public function extractFrom(string $html, array $fields, string $each, string $baseUrl): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $text = static::cleanText($document->body->textContent ?? $document->documentElement->textContent ?? '');

        if ($each === '') {
            return ['data' => $this->extract($document, $fields, $baseUrl), 'text' => $text];
        }

        $items = [];

        foreach ($this->select($document, $each, true) as $element) {
            $items[] = $this->extract($element, $fields, $baseUrl);
        }

        return ['items' => $items, 'count' => count($items), 'text' => $text];
    }

    /**
     * The values of the fields, looked for inside $scope.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     *
     * @throws DOMException when a selector is not valid
     */
    protected function extract(HTMLDocument|Element $scope, array $fields, string $baseUrl): array
    {
        $values = [];

        foreach ($fields as $field) {
            $name = trim((string) ($field['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $selector = trim((string) ($field['selector'] ?? ''));
            $elements = $selector === ''
                ? [$scope instanceof HTMLDocument ? $scope->documentElement : $scope]
                : $this->select($scope, $selector, (bool) ($field['all'] ?? false), $name);
            $read = array_map(fn (?Element $element) => $element === null ? null : $this->read($element, $field, $baseUrl), $elements);

            $values[$name] = ($field['all'] ?? false) ? array_values(array_filter($read, fn (mixed $value) => $value !== null)) : ($read[0] ?? null);
        }

        return $values;
    }

    /**
     * The elements a selector matches inside $scope: every one, or the first.
     *
     * @return list<Element>
     *
     * @throws DOMException when the selector is not valid
     */
    protected function select(ParentNode $scope, string $selector, bool $all, ?string $field = null): array
    {
        try {
            if ($all) {
                return iterator_to_array($scope->querySelectorAll($selector), false);
            }

            $element = $scope->querySelector($selector);

            return $element === null ? [] : [$element];
        } catch (DOMException) {
            throw new DOMException(Str::ucfirst($field === null
                ? __('nodes.extract_html.repeat_selector_is_not_valid', ['selector' => $selector])
                : __('nodes.extract_html.field_selector_is_not_valid', ['name' => $field, 'selector' => $selector])));
        }
    }

    /**
     * What a field reads from one element.
     *
     * @param  array<string, mixed>  $field
     */
    protected function read(Element $element, array $field, string $baseUrl): ?string
    {
        return match ($field['read'] ?? self::READ_TEXT) {
            self::READ_HTML => $element->innerHTML,
            self::READ_OUTER_HTML => $element->ownerDocument instanceof HTMLDocument ? $element->ownerDocument->saveHtml($element) : null,
            self::READ_ATTRIBUTE => $this->attribute($element, strtolower(trim((string) ($field['attribute'] ?? ''))), $baseUrl),
            default => static::cleanText($element->textContent ?? ''),
        };
    }

    protected function attribute(Element $element, string $name, string $baseUrl): ?string
    {
        $value = $name === '' ? null : $element->getAttribute($name);

        if ($value === null || $baseUrl === '' || ! in_array($name, self::LINK_ATTRIBUTES, true)) {
            return $value;
        }

        try {
            return (string) UriResolver::resolve(new Uri($baseUrl), new Uri(trim($value)));
        } catch (InvalidArgumentException) {
            return $value;
        }
    }

    /**
     * Text with runs of whitespace made one space, and trimmed.
     */
    public static function cleanText(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }

    public static function isValidSelector(string $selector): bool
    {
        try {
            HTMLDocument::createEmpty()->querySelector($selector);

            return true;
        } catch (DOMException) {
            return false;
        }
    }
}
