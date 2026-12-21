<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_healthcheck_endpoint_returns_ok(): void
    {
        $this->get('/up')->assertOk();
    }
}
