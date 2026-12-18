<?php

namespace App\Filament\Resources\Orders\Tables\Actions;

use function Filament\Support\generate_href_html;

trait RendersOrderLink
{
    public function toHtml(): string
    {
        if ($this->isHidden()) {
            return '';
        }

        $url = $this->getUrl();
        // Only the ordinary GET links use the small renderer. Leave disabled,
        // modal and confirmation/POST actions to Filament's original renderer.
        if (blank($url) || $this->isDisabled() || $this->shouldPostToUrl() || $this->isConfirmationRequired()) {
            return parent::toHtml();
        }

        $newTab = $this->shouldOpenUrlInNewTab();
        $attributes = generate_href_html($url, $newTab)->toHtml();
        $rel = $newTab ? ' rel="noopener noreferrer"' : '';

        return '<a class="fi-link fi-size-sm" data-compact-order-link="'.e($this->getName()).'" '.$attributes.$rel.'>'.e($this->getLabel()).'</a>';
    }
}
