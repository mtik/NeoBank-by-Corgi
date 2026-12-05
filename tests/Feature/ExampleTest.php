<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_front_page_sends_a_guest_to_login(): void
    {
        $this->get('/')->assertRedirect(route('login'));
    }
}
