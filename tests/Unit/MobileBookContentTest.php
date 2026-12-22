<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\Mobile\MobileBookContent;
use PHPUnit\Framework\TestCase;

class MobileBookContentTest extends TestCase
{
    public function test_paragraphs_preserve_croatian_text_and_decode_entities(): void
    {
        $this->assertSame([
            ['type' => 'paragraph', 'text' => 'Prvi & drugi.'],
            ['type' => 'paragraph', 'text' => 'Treći red.'],
        ], MobileBookContent::blocks('<p>Prvi &amp; drugi.</p><script>hidden</script><div>Treći&nbsp;red.</div>'));
    }

    public function test_headings_standalone_bold_and_mixed_inline_text_preserve_order(): void
    {
        $html = "<h1>Knjiga</h1>\n<h6>Prvo izdanje</h6><div> <b>Uvod</b> </div>"
            . "<p><strong>Važna</strong> napomena.<br><strong>Bilješke</strong></p>"
            . "Redak 1\r\nRedak 2\n\n   Redak 3";
        $this->assertSame([
            ['type' => 'heading', 'text' => 'Knjiga'],
            ['type' => 'heading', 'text' => 'Prvo izdanje'],
            ['type' => 'heading', 'text' => 'Uvod'],
            ['type' => 'paragraph', 'text' => 'Važna napomena.'],
            ['type' => 'heading', 'text' => 'Bilješke'],
            ['type' => 'paragraph', 'text' => 'Redak 1'],
            ['type' => 'paragraph', 'text' => 'Redak 2'],
            ['type' => 'paragraph', 'text' => 'Redak 3'],
        ], MobileBookContent::blocks($html));
    }

    public function test_public_link_labels_are_kept_without_urls_or_active_content(): void
    {
        $html = '<style>p { display:none }</style><!-- urednik -->'
            . '<script>hidden()</script><iframe src="https://example.test/">sakrij</iframe>'
            . '<template>privatno</template><div hidden>skriveno</div>'
            . '<p>Vidi <a href="/knjige/roman/naslov"><em>drugi svezak</em></a> (https://example.test/book).</p>'
            . '<p><a href="https://example.test">www.example.test</a></p>'
            . '<p>[/knjige/primjer/naslov]</p><p>antikvarijat-biblos.hr/knjige/prva</p>';
        $this->assertSame([
            ['type' => 'paragraph', 'text' => 'Vidi drugi svezak.'],
        ], MobileBookContent::blocks($html));
    }

    public function test_editor_weighted_headings_and_escaped_markup_are_plain_text(): void
    {
        $this->assertSame([
            ['type' => 'heading', 'text' => 'Sadržaj'],
            ['type' => 'paragraph', 'text' => 'Izdanje 2.'],
        ], MobileBookContent::blocks(
            '<p><span style="font-weight: 700;">Sadržaj</span></p>'
            . '<div>&lt;script&gt;hidden()&lt;/script&gt;&lt;i&gt;Izdanje 2.&lt;/i&gt;</div>'
        ));
    }

    public function test_nested_list_items_and_quotes_retain_their_semantics(): void
    {
        $this->assertSame([
            ['type' => 'listItem', 'text' => 'Prva'],
            ['type' => 'listItem', 'text' => 'Druga'],
            ['type' => 'quote', 'text' => 'Citat.'],
            ['type' => 'paragraph', 'text' => 'Kraj.'],
        ], MobileBookContent::blocks(
            '<ol><li><b>Prva</b></li><li><p>Druga</p></li></ol><blockquote><p>Citat.</p></blockquote>Kraj.'
        ));
    }

    public function test_tables_keep_headers_blank_cells_and_multiline_values(): void
    {
        $html = '<p>Prije</p><table><thead><tr><th>Vol.</th><th>Naslov</th><th>Godina</th></tr></thead>'
            . '<tbody><tr><td>1</td><td>Prvi<br>dio</td><td></td></tr>'
            . '<tr><td>2</td><td><a href="/knjige/test">Drugi dio</a></td><td>1981<script>skriveno</script></td></tr>'
            . '<tr><td>&nbsp;</td><td></td></tr></tbody></table>Poslije';
        $this->assertSame([
            ['type' => 'paragraph', 'text' => 'Prije'],
            ['type' => 'table', 'rows' => [
                ['Vol.', 'Naslov', 'Godina'], ['1', 'Prvi dio', ''], ['2', 'Drugi dio', '1981'],
            ], 'hasHeader' => true],
            ['type' => 'paragraph', 'text' => 'Poslije'],
        ], MobileBookContent::blocks($html));
    }

    public function test_table_row_labels_are_not_a_column_header_and_empty_content_is_skipped(): void
    {
        $this->assertSame([
            ['type' => 'table', 'rows' => [['Godina', '1993'], ['Broj', '0']], 'hasHeader' => false],
        ], MobileBookContent::blocks(
            '<table><tr><th>Godina</th><td>1993</td></tr><tr><th>Broj</th><td>0</td></tr></table>'
        ));
        $this->assertSame([], MobileBookContent::blocks('<table><tr><td> </td></tr></table><br><hr>'));
        $this->assertSame([], MobileBookContent::blocks(''));
    }
}
