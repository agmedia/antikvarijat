<?php

namespace App\Http\Controllers\Api\Mobile;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

final class MobileBookContent
{
    public const URL = '~(?<![\pL\pN_./@-])(?:https?://|//|www\.|antikvarijat-biblos\.hr/|/?(?:knjige|zemljovidi-i-vedute)/)[^\s<>"\x27()\[\]{}]+~iu';

    private array $blocks = [];
    private string $line = '';
    private bool $allBold = true;

    public static function blocks(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }

        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . str_replace("\0", '', $html) . '</body>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $parser = new self();
        $parser->visit($document);
        $parser->flush('paragraph');

        return $parser->blocks;
    }

    private function visit(DOMNode $node, string $type = 'paragraph', bool $bold = false): void
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            foreach (preg_split('/\R/u', $node->nodeValue) as $index => $part) {
                if ($index > 0) {
                    $this->flush($type);
                }
                $this->line .= $part;
                if (!$bold && preg_match('/\S/u', $part)) {
                    $this->allBold = false;
                }
            }
            return;
        }

        $tag = $node->nodeName;
        if (in_array($tag, ['head', 'script', 'style', 'iframe', 'object', 'template', 'noscript', 'svg', 'form'], true)
            || ($node instanceof DOMElement && $node->hasAttribute('hidden'))) {
            return;
        }
        if ($tag === 'br' || $tag === 'hr') {
            $this->flush($type);
            return;
        }
        if ($tag === 'table') {
            $this->flush($type);
            $this->table($node);
            return;
        }

        $heading = in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true);
        $block = $heading || in_array($tag, ['p', 'div', 'section', 'li', 'blockquote', 'ul', 'ol', 'pre'], true);
        if ($block) {
            $this->flush($type);
            $type = $heading ? 'heading' : (['li' => 'listItem', 'blockquote' => 'quote'][$tag] ?? $type);
        }
        $bold = $bold || $tag === 'strong' || $tag === 'b'
            || ($node instanceof DOMElement && preg_match('/\bfont-weight\s*:\s*(?:bold|[6-9]00)\b/i', $node->getAttribute('style')));
        foreach ($node->childNodes as $child) {
            $this->visit($child, $type, $bold);
        }
        if ($block) {
            $this->flush($type);
        }
    }

    private function flush(string $type): void
    {
        if ($this->line === '') {
            return;
        }
        // Some older descriptions include escaped HTML inside the actual markup.
        $text = preg_match('~</?[a-z][^>]*>~i', $this->line) ? MobileContent::text($this->line) : $this->line;
        $text = preg_replace(self::URL, '', $text);
        $text = preg_replace('/\(\s*\)|\[\s*\]/u', '', $text);
        $text = preg_replace('/\h+/u', ' ', $text);
        $text = trim(preg_replace('/ +(?=[,.;:!?])/u', '', $text));
        if ($text !== '') {
            if ($this->allBold && $type === 'paragraph') {
                $type = 'heading';
            }
            $this->blocks[] = ['type' => $type, 'text' => $text];
        }
        $this->line = '';
        $this->allBold = true;
    }

    private function table(DOMElement $table): void
    {
        $rows = [];
        $hasHeader = false;
        $xpath = new DOMXPath($table->ownerDocument);
        foreach ($xpath->query('./tr|./thead/tr|./tbody/tr|./tfoot/tr', $table) as $row) {
            $cells = [];
            $allHeaders = true;
            foreach ($xpath->query('./th|./td', $row) as $cell) {
                // Reuse the text rules, but keep the entire cell in its original column.
                $content = new self();
                $content->visit($cell);
                $content->flush('paragraph');
                $cells[] = implode(' ', array_column($content->blocks, 'text'));
                $allHeaders = $allHeaders && $cell->nodeName === 'th';
            }
            if (implode('', $cells) === '') {
                continue;
            }
            if (!$rows) {
                $hasHeader = $row->parentNode->nodeName === 'thead' || $allHeaders;
            }
            $rows[] = $cells;
        }
        if ($rows) {
            $this->blocks[] = ['type' => 'table', 'rows' => $rows, 'hasHeader' => $hasHeader];
        }
    }
}
