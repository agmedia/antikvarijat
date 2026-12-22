<?php

namespace App\Services\Mobile;

use App\Http\Controllers\Api\Mobile\MobileBook;
use App\Http\Controllers\Api\Mobile\MobileContent;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Facades\Schema;

final class RichContent
{
    private array $blocks = [];
    private array $runs = [];
    private array $block = ['type' => 'paragraph'];

    public static function url(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || strlen($value) > 4096 || preg_match('~[\x00-\x1f\x7f\\\\<>"]~', $value)) {
            return null;
        }
        if (substr($value, 0, 2) === '//') {
            $value = 'https:'.$value;
        } elseif (preg_match('~^(?:www\.|antikvarijat-biblos\.hr/)~i', $value)) {
            $value = 'https://'.$value;
        } elseif (!preg_match('~^https?://~i', $value)) {
            if (preg_match('~^[^/?#]*:~', $value)) {
                return null;
            }
            $value = rtrim(config('mobile.web_url'), '/').'/'.ltrim($value, '/');
        }
        $parts = parse_url($value);
        if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || !filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        return preg_replace('~^https?://~i', 'https://', str_replace(' ', '%20', $value));
    }

    public static function blocks(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }
        $doc = self::visibleDocument($html);
        $reader = new self();
        $reader->visit($doc, ['bold' => false, 'italic' => false]);
        $reader->flush();
        $reader->resolveBooks();

        return $reader->blocks;
    }

    /** Shared with the older text, sections and linked-books serializers. */
    public static function visibleDocument(string $html): DOMDocument
    {
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><body>'.str_replace("\0", '', $html).'</body>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($doc);
        foreach ($xpath->query('//comment()|//head|//script|//style|//iframe|//object|//embed|//template|//noscript|//form|//svg|//math|//input|//button|//textarea|//*[@hidden or @aria-hidden="true"]') as $node) {
            $node->parentNode->removeChild($node);
        }
        foreach ($xpath->query('//*[@style]') as $node) {
            if (preg_match('/(?:display\s*:\s*none|visibility\s*:\s*hidden)/i', $node->getAttribute('style'))) {
                $node->parentNode->removeChild($node);
            }
        }
        return $doc;
    }

    private function visit(DOMNode $node, array $style): void
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            $text = $node->nodeValue;
            if (preg_match('~</?[a-z][^>]*>~i', $text)) {
                $text = MobileContent::text($text);
            }
            $this->append(preg_replace('/\s+/u', ' ', $text), $style);
            return;
        }

        $tag = $node->nodeName;
        $outer = $this->block;
        if ($node instanceof DOMElement) {
            if ($tag === 'br') {
                $this->append("\n", $style);
                return;
            }
            if ($tag === 'hr' || $tag === 'figcaption') {
                $this->flush();
                return;
            }
            if ($tag === 'img') {
                $src = self::url($node->getAttribute('data-src') ?: $node->getAttribute('src'));
                if ($src) {
                    $this->flush();
                    $caption = (new DOMXPath($node->ownerDocument))->evaluate('string(ancestor::figure[1]/figcaption)', $node);
                    $this->blocks[] = array_filter(['type' => 'image', 'imageUrl' => $src,
                        'alt' => MobileContent::text($node->getAttribute('alt')),
                        'caption' => MobileContent::text($caption ?: $node->getAttribute('title'))], 'strlen');
                }
                return;
            }
            if ($tag === 'table') {
                $this->flush();
                $this->table($node);
                return;
            }
            if ($tag === 'a' && ($href = self::url($node->getAttribute('href')))) {
                $style['url'] = $href;
            }
            $css = $node->getAttribute('style');
            $style['bold'] = $style['bold'] || in_array($tag, ['b', 'strong'], true)
                || preg_match('/font-weight\s*:\s*(bold|[6-9]00)/i', $css);
            $style['italic'] = $style['italic'] || in_array($tag, ['i', 'em', 'cite'], true)
                || preg_match('/font-style\s*:\s*(italic|oblique)/i', $css);
        }

        $heading = preg_match('/^h([1-6])$/', $tag, $match);
        $isBlock = $heading || in_array($tag, ['p', 'div', 'section', 'article', 'blockquote', 'li', 'ol', 'ul', 'figure', 'pre'], true);
        if ($isBlock) {
            $this->flush();
            if ($heading) {
                $this->block = ['type' => 'heading', 'level' => (int) $match[1]];
            } elseif ($tag === 'blockquote') {
                $this->block = ['type' => 'quote'];
            } elseif ($tag === 'li') {
                $this->block = ['type' => 'listItem'];
                if ($node->parentNode->nodeName === 'ol') {
                    $this->block['number'] = (int) $node->getAttribute('value');
                }
            }
        }
        $number = $tag === 'ol' && $node->hasAttribute('start') ? (int) $node->getAttribute('start') : 1;
        foreach ($node->childNodes as $child) {
            if ($tag === 'ol' && $child->nodeName === 'li') {
                if ($child->hasAttribute('value')) {
                    $number = (int) $child->getAttribute('value');
                }
                $child->setAttribute('value', (string) $number++);
            }
            $this->visit($child, $style);
        }
        if ($isBlock) {
            $this->flush();
            $this->block = $outer;
        }
    }

    private function append(string $text, array $style): void
    {
        $last = count($this->runs) - 1;
        if ($last < 0 || preg_match('/[ \n]$/D', $this->runs[$last]['text'])) {
            $text = ltrim($text, ' ');
        }
        if ($text === '') {
            return;
        }
        if ($last >= 0 && array_diff_key($this->runs[$last], ['text' => true]) === $style) {
            $this->runs[$last]['text'] .= $text;
        } else {
            $this->runs[] = ['text' => $text] + $style;
        }
    }

    private function flush(): void
    {
        while ($this->runs) {
            $last = count($this->runs) - 1;
            $this->runs[$last]['text'] = rtrim($this->runs[$last]['text']);
            if ($this->runs[$last]['text'] !== '') {
                $this->blocks[] = $this->block + ['text' => implode('', array_column($this->runs, 'text')), 'runs' => $this->runs];
                break;
            }
            array_pop($this->runs);
        }
        $this->runs = [];
    }

    private function table(DOMElement $node): void
    {
        $xpath = new DOMXPath($node->ownerDocument);
        $rows = [];
        $hasHeader = false;
        foreach ($xpath->query('./tr|./thead/tr|./tbody/tr|./tfoot/tr', $node) as $row) {
            $cells = [];
            $headers = true;
            foreach ($xpath->query('./th|./td', $row) as $cell) {
                $cells[] = MobileContent::text($node->ownerDocument->saveHTML($cell));
                $headers = $headers && $cell->nodeName === 'th';
            }
            if ($cells) {
                if (!$rows) {
                    $hasHeader = $headers || $row->parentNode->nodeName === 'thead';
                }
                $rows[] = $cells;
            }
        }
        if ($rows) {
            $this->blocks[] = compact('rows', 'hasHeader') + ['type' => 'table'];
        }
    }

    private function resolveBooks(): void
    {
        $paths = [];
        foreach ($this->blocks as $i => $block) {
            foreach ($block['runs'] ?? [] as $j => $run) {
                if (isset($run['url']) && in_array(strtolower(parse_url($run['url'], PHP_URL_HOST)),
                    ['www.antikvarijat-biblos.hr', 'antikvarijat-biblos.hr', parse_url(config('mobile.web_url'), PHP_URL_HOST)], true)) {
                    $path = trim(rawurldecode((string) parse_url($run['url'], PHP_URL_PATH)), '/');
                    if (preg_match('~^(knjige|zemljovidi-i-vedute|en/books|en/maps-and-views)/~', $path)) {
                        $paths[$path][] = [$i, $j];
                    }
                }
            }
        }
        if (!$paths || !Schema::hasTable('products')) {
            return;
        }
        $columns = Schema::hasColumn('products', 'url_en') ? ['url', 'url_en'] : ['url'];
        $keys = array_slice(array_keys($paths), 0, 200);
        $products = MobileBook::query()->where(function ($query) use ($columns, $keys) {
            foreach ($columns as $column) {
                $query->orWhereIn($column, $keys);
            }
        })->toBase()->select(array_merge(['id'], $columns))->get();
        foreach ($columns as $column) {
            foreach ($products->groupBy($column) as $key => $matches) {
                if ($matches->count() === 1) {
                    foreach ($paths[$key] ?? [] as [$i, $j]) {
                        $this->blocks[$i]['runs'][$j]['bookId'] = (int) $matches->first()->id;
                    }
                }
            }
        }
    }
}
