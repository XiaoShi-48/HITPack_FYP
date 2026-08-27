<?php

namespace App\Services\Chat;

class DomainGuard
{
    protected string $pattern = '/\b(weather|cuaca|news|politik|bitcoin|share price|saham)\b/i';

    // Blocks off-topic messages before they reach the AI, returning a localized refusal or null if on-topic.
    public function block(string $msg, string $lang): ?string
    {
        if (!preg_match($this->pattern, $msg)) {
            return null;
        }

        return match ($lang) {
            'ms' => 'Saya hanya membantu berkaitan pembungkusan biodegradasi dan produk HITPack.',
            'zh' => '我只能协助环保包装与相关产品。',
            default => 'I can only assist with biodegradable packaging and HITPack products.'
        };
    }
}