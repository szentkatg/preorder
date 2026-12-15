<?php

namespace Tests\Feature\Partner;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PartnerLanguagePickerTest extends TestCase
{
    public static function flags(): array
    {
        return [['HU', 'hu.svg'], ['en', 'gb.svg'], ['FR', 'globe.svg'], [null, 'globe.svg'], ['../../outside', 'globe.svg']];
    }

    #[DataProvider('flags')]
    public function test_picker_uses_a_local_image_outside_the_native_select_instead_of_emoji(?string $code, string $file): void
    {
        app()->setLocale('hu');
        $languages = collect([(object) ['id' => 1, 'code' => 'HU'], (object) ['id' => 2, 'code' => 'EN']]);
        if ($code !== null) {
            $languages->push((object) ['id' => 3, 'code' => $code]);
        }
        $html = Blade::render('<x-partner-language-picker :languages="$languages" :selected-id="$selectedId" model="languageId" />',
            ['languages' => $languages, 'selectedId' => $code === null ? null : 3]);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $this->assertSame(1, $xpath->query('//label/img[@data-partner-language-flag]')->length);
        $image = $xpath->query('//img')->item(0);
        $this->assertSame(asset('images/flags/'.$file), $image->getAttribute('src'));
        $this->assertSame('', $image->getAttribute('alt'));
        $this->assertSame('true', $image->getAttribute('aria-hidden'));
        $this->assertSame('24', $image->getAttribute('width'));
        $this->assertSame('16', $image->getAttribute('height'));
        $this->assertSame(0, $xpath->query('//select//img')->length);
        $select = $xpath->query('//label/select')->item(0);
        $this->assertSame('languageId', $select->getAttribute('wire:model.live'));
        $this->assertSame('Nyelv', $select->getAttribute('aria-label'));
        $this->assertSame($code === null ? 0 : 1, $xpath->query('//select/option[@selected]')->length);
        if ($code !== null) {
            $this->assertSame('3', $xpath->query('//select/option[@selected]')->item(0)->getAttribute('value'));
        }
        $this->assertStringContainsString('HU', $select->textContent);
        $this->assertStringContainsString('EN', $select->textContent);
        $this->assertStringNotContainsString('🇭🇺', $html);
        $this->assertStringNotContainsString('🇬🇧', $html);
        $this->assertStringNotContainsString('🌐', $html);
    }

    public function test_flag_assets_are_self_contained_valid_svg_files(): void
    {
        foreach (['hu.svg', 'gb.svg', 'globe.svg'] as $file) {
            $svg = file_get_contents(public_path('images/flags/'.$file));
            $document = new DOMDocument;
            $this->assertTrue($document->loadXML($svg, LIBXML_NONET));
            $this->assertSame('svg', $document->documentElement->localName);
            $this->assertNotEmpty($document->documentElement->getAttribute('viewBox'));
            $this->assertSame(0, (new DOMXPath($document))->query('//*[local-name()="script" or local-name()="foreignObject" or local-name()="image"]')->length);
            $this->assertStringNotContainsString('href=', $svg);
        }
    }
}
