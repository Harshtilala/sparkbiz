<?php

namespace Tests\Unit;

use App\Services\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    public function test_removes_dangerous_tags_event_handlers_and_javascript_urls(): void
    {
        $sanitizer = new HtmlSanitizer;

        $dirty = '<p onclick="alert(1)" style="position:fixed">Hello <strong>World</strong></p>'
            .'<script>alert("xss")</script>'
            .'<iframe src="https://evil.test"></iframe>'
            .'<form action="/steal"><input name="pw"></form>'
            .'<img src="https://example.com/logo.png" onerror="alert(2)" alt="Logo">'
            .'<img src="javascript:alert(3)" alt="Bad">'
            .'<a href="javascript:alert(4)">Bad link</a>'
            .'<a href="https://example.com">Safe link</a>'
            .'<!-- secret comment -->';

        $clean = $sanitizer->sanitize($dirty);

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('<iframe', $clean);
        $this->assertStringNotContainsString('<form', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('style=', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('secret comment', $clean);

        $this->assertStringContainsString('<strong>World</strong>', $clean);
        $this->assertStringContainsString('src="https://example.com/logo.png"', $clean);
        $this->assertStringContainsString('href="https://example.com"', $clean);
        $this->assertStringContainsString('rel="noopener noreferrer nofollow"', $clean);
    }

    public function test_wrap_for_iframe_includes_strict_csp_meta_tag(): void
    {
        $sanitizer = new HtmlSanitizer;
        $document = $sanitizer->wrapForIframe('<p>नमस्ते &amp; Hello</p>');

        $this->assertStringContainsString('Content-Security-Policy', $document);
        $this->assertStringContainsString("default-src 'none'", $document);
        $this->assertStringContainsString('नमस्ते', $document);
    }
}
