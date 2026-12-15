<?php

namespace Tests\Feature;

use Tests\TestCase;

class LangFaTest extends TestCase
{
    public function test_validation_messages_are_persian(): void
    {
        $this->app->setLocale('fa');

        $this->assertSame('فیلد نام لازم است.', trans('validation.required', ['attribute' => 'نام']));
    }
}
