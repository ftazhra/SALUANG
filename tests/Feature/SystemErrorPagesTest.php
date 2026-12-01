<?php

namespace Tests\Feature;

use Tests\TestCase;

class SystemErrorPagesTest extends TestCase
{
    public function test_not_found_page_shows_a_friendly_message_without_diagnostics(): void
    {
        config()->set('app.debug', false);

        $this->get('/page-not-found-for-system-message-test')
            ->assertNotFound()
            ->assertSee('Halaman tidak ditemukan')
            ->assertSee('Kembali ke Beranda SALUANG')
            ->assertDontSee('Stack trace')
            ->assertDontSee('HTTP 404');
    }
}
