<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_spa_shell_is_served(): void
    {
        $this->withoutVite();

        $this->get('/')->assertOk();
        $this->get('/login')->assertOk();
        $this->get('/halaman-apa-saja')->assertOk();
    }
}
