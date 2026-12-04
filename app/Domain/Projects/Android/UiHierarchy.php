<?php

namespace App\Domain\Projects\Android;

use DOMDocument;
use DOMElement;
use RuntimeException;

/**
 * XML do `uiautomator dump` → texto curto que o Claude lê, com `[ref=N]`
 * em cada elemento útil (mesma cara do preview_snapshot da web), e o
 * centro de cada ref pra tocar depois. Puro: sem adb, testável.
 */
final class UiHierarchy
{
    /**
     * @param  string  $text  árvore legível
     * @param  array<int, array{x: int, y: int}>  $refs  ref → centro na tela
     */
    private function __construct(public readonly string $text, public readonly array $refs) {}

    public static function parse(string $xml, ?string $filter = null): self
    {
        $doc = new DOMDocument;
        if (trim($xml) === '' || ! @$doc->loadXML($xml)) {
            throw new RuntimeException('Não consegui ler a tela (uiautomator dump vazio ou inválido).');
        }

        $lines = [];
        $refs = [];
        $filter = $filter !== null && trim($filter) !== '' ? mb_strtolower(trim($filter)) : null;

        $walk = function (DOMElement $node, int $depth) use (&$walk, &$lines, &$refs, $filter) {
            $shown = false;

            if ($node->nodeName === 'node' && ($line = self::describe($node)) !== null) {
                if ($filter === null || str_contains(mb_strtolower($line), $filter)) {
                    $center = self::center($node->getAttribute('bounds'));
                    $ref = count($refs) + 1;
                    if ($center !== null) {
                        $refs[$ref] = $center;
                    }
                    $lines[] = str_repeat('  ', $filter === null ? $depth : 0)."[ref={$ref}] {$line}";
                    $shown = true;
                }
            }

            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $walk($child, $depth + ($shown ? 1 : 0));
                }
            }
        };

        $walk($doc->documentElement, 0);

        return new self($lines === [] ? '(tela sem elementos com texto ou toque)' : implode("\n", $lines), $refs);
    }

    /** null = nó sem nada pra ler nem tocar (layout puro). */
    private static function describe(DOMElement $node): ?string
    {
        $text = trim($node->getAttribute('text'));
        $desc = trim($node->getAttribute('content-desc'));
        $id = $node->getAttribute('resource-id');
        $flags = array_keys(array_filter([
            'clicável' => $node->getAttribute('clickable') === 'true',
            'editável' => self::isEditable($node),
            'rolável' => $node->getAttribute('scrollable') === 'true',
            'marcado' => $node->getAttribute('checked') === 'true',
            'focado' => $node->getAttribute('focused') === 'true',
            'desativado' => $node->getAttribute('enabled') === 'false',
        ]));

        if ($text === '' && $desc === '' && array_diff($flags, ['desativado', 'focado']) === []) {
            return null;
        }

        $class = substr(strrchr('.'.$node->getAttribute('class'), '.'), 1) ?: 'View';
        $label = $text !== '' ? ' "'.self::clip($text).'"' : '';
        $label .= $desc !== '' && $desc !== $text ? ' ('.self::clip($desc).')' : '';
        $id = $id !== '' ? ' #'.preg_replace('/^.*:id\//', '', $id) : '';

        return $class.$label.$id.($flags ? ' ['.implode(', ', $flags).']' : '');
    }

    private static function isEditable(DOMElement $node): bool
    {
        return str_contains($node->getAttribute('class'), 'EditText');
    }

    /** "[x1,y1][x2,y2]" → centro. */
    private static function center(string $bounds): ?array
    {
        if (! preg_match('/^\[(\d+),(\d+)\]\[(\d+),(\d+)\]$/', $bounds, $m)) {
            return null;
        }

        return ['x' => intdiv((int) $m[1] + (int) $m[3], 2), 'y' => intdiv((int) $m[2] + (int) $m[4], 2)];
    }

    private static function clip(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', $value);

        return mb_strlen($value) > 120 ? mb_substr($value, 0, 120).'…' : $value;
    }
}
