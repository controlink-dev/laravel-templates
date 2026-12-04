<?php

namespace Controlink\Templates\Tests\Unit;

use Controlink\Templates\Output\Pdf\PageStructure;
use Controlink\Templates\Tests\TestCase;
use Controlink\Templates\Types\TemplateType;

/**
 * The `last_page` scope (CGE-167, Despacho 8632/2014 2.2.11): "Os apuramentos globais de base tributável,
 * apuramento de impostos e total do documento, quando existirem, devem constar exclusivamente na última
 * página." The header and the footer repeat on every sheet, so a field bound to a `last_page` value prints
 * empty, and a code slot bound to one is not drawn, on every page but the last, in whichever zone it sits.
 */
class LastPageScopePaginationTest extends TestCase
{
    private const HEADER_TOTAL = '<div class="block" data-tpl-type="data-field" data-tpl-binding="totais.total_a_pagar" id="tpl-total">{{ totais.total_a_pagar }}</div>';

    private const FOOTER_QR = '<img class="block block--code" data-tpl-type="code-slot" data-tpl-binding="documento.qr" id="tpl-qr" alt="">';

    private const HEADER_NUMBER = '<div class="block" data-tpl-type="data-field" data-tpl-binding="documento.numero" id="tpl-number">{{ documento.numero }}</div>';

    public function test_a_last_page_value_prints_only_on_the_last_page(): void
    {
        foreach (['stacked (carry)' => $this->type(carry: true), 'single table' => $this->type(carry: false)] as $flow => $type) {
            $pages = (new PageStructure)->build($this->layout(), $type, ['a' => $this->rows(120)])['pages'];
            $last  = array_pop($pages);

            $this->assertNotEmpty($pages, $flow);

            foreach ($pages as $index => $page) {
                $this->assertStringContainsString('id="tpl-total"></div>', $page['template'], "{$flow}, page {$index}");
                $this->assertStringNotContainsString('{{ totais.total_a_pagar }}', $page['template'], "{$flow}, page {$index}");
                $this->assertStringNotContainsString('data-tpl-binding="documento.qr"', $page['template'], "{$flow}, page {$index}");
                // Every other field of the header repeats as drawn (2.2.11: type and number on every page).
                $this->assertStringContainsString('{{ documento.numero }}', $page['template'], "{$flow}, page {$index}");
            }

            $this->assertStringContainsString(self::HEADER_TOTAL, $last['template'], $flow);
            $this->assertStringContainsString('data-tpl-binding="documento.qr"', $last['template'], $flow);
        }
    }

    public function test_a_one_page_document_keeps_its_last_page_values(): void
    {
        $pages = (new PageStructure)->build($this->layout(), $this->type(carry: true), ['a' => $this->rows(3)])['pages'];

        $this->assertCount(1, $pages);
        $this->assertStringContainsString(self::HEADER_TOTAL, $pages[0]['template']);
        $this->assertStringContainsString('data-tpl-binding="documento.qr"', $pages[0]['template']);
    }

    public function test_without_the_scope_the_header_and_footer_repeat_unchanged(): void
    {
        $pages = (new PageStructure)->build($this->layout(), $this->type(carry: true, scoped: false), ['a' => $this->rows(120)])['pages'];

        $this->assertGreaterThan(1, count($pages));

        foreach ($pages as $index => $page) {
            $this->assertStringContainsString(self::HEADER_TOTAL, $page['template'], "page {$index}");
            $this->assertStringContainsString(self::FOOTER_QR, $page['template'], "page {$index}");
        }
    }

    public function test_the_scope_is_accepted_on_a_value_the_law_does_not_name(): void
    {
        $config = $this->config(carry: false, scoped: true);

        foreach ($config['bindings'] as $index => $binding) {
            if ($binding['key'] === 'totais.total_iliquido') {
                $config['bindings'][$index]['scope'] = 'last_page';
            }
        }

        $type = TemplateType::fromConfig('invoice', $config);

        $this->assertSame('last_page', $type->binding('totais.total_iliquido')['scope']);
        $this->assertContains('last_page', TemplateType::SCOPES);
    }

    private function type(bool $carry, bool $scoped = true): TemplateType
    {
        return TemplateType::fromConfig('invoice', $this->config($carry, $scoped));
    }

    /** @return array<string, mixed> */
    private function config(bool $carry, bool $scoped): array
    {
        $config = (require __DIR__.'/../Fixtures/types/invoice.php')['invoice'];

        if ($carry) {
            $config['pdf']['carry'] = ['collection' => 'a', 'column' => 'v'];
        }

        if ($scoped) {
            foreach ($config['bindings'] as $index => $binding) {
                if (in_array($binding['key'], ['totais.total_a_pagar', 'documento.qr'], true)) {
                    $config['bindings'][$index]['scope'] = 'last_page';
                }
            }
        }

        return $config;
    }

    private function layout(): string
    {
        return '<div class="page">'
            .'<div class="zone zone--header" data-tpl-zone="header">'.self::HEADER_NUMBER.self::HEADER_TOTAL.'</div>'
            .'<div class="zone zone--body" data-tpl-zone="body">'
            .'<div class="block block--lines" data-tpl-type="line-table" data-tpl-collection="a" id="tpl-a" style="top:0mm">'
            .'<table class="lines"><thead><tr><th>C</th><th>V</th></tr></thead><tbody>'
            .'{% for linha in a %}<tr><td>{{ linha.c }}</td><td>{{ linha.v }}</td></tr>{% endfor %}'
            .'</tbody></table></div></div>'
            .'<div class="zone zone--footer" data-tpl-zone="footer">'.self::FOOTER_QR.'</div>'
            .'</div>';
    }

    /** @return array<int, array{c: string, v: int}> */
    private function rows(int $count): array
    {
        return array_map(fn (int $i): array => ['c' => 'a-'.$i, 'v' => 10], range(1, $count));
    }
}
