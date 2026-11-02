<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SetUsernameCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_sets_username_from_argument_and_option_in_lowercase(): void
    {
        $user = User::factory()->create(['email' => 'editor@example.com']);

        $this->artisan('ava:set-username', ['email' => 'editor@example.com', '--username' => 'News_Editor'])
            ->expectsOutputToContain('news_editor')
            ->assertSuccessful();

        $this->assertSame('news_editor', $user->fresh()?->username);
    }

    public function test_it_asks_for_email_and_username_when_not_given(): void
    {
        $user = User::factory()->create(['email' => 'asked@example.com']);

        $this->artisan('ava:set-username')
            ->expectsQuestion('User email', 'asked@example.com')
            ->expectsQuestion('New username', 'asked.user')
            ->assertSuccessful();

        $this->assertSame('asked.user', $user->fresh()?->username);
    }

    public function test_it_fails_for_unknown_email(): void
    {
        $this->artisan('ava:set-username', ['email' => 'nobody@example.com', '--username' => 'someone'])
            ->expectsOutputToContain('No user found')
            ->assertFailed();
    }

    public function test_it_rejects_invalid_username_without_saving(): void
    {
        $user = User::factory()->create(['email' => 'invalid@example.com', 'username' => 'old_name']);

        foreach (['ab', 'with space', 'mail@sign', str_repeat('a', 31)] as $invalid) {
            $this->artisan('ava:set-username', ['email' => 'invalid@example.com', '--username' => $invalid])
                ->expectsOutputToContain('3 to 30 characters')
                ->assertFailed();
        }

        $this->assertSame('old_name', $user->fresh()?->username);
    }

    public function test_it_rejects_username_taken_by_another_user_regardless_of_case(): void
    {
        User::factory()->create(['username' => 'taken']);
        $user = User::factory()->create(['email' => 'second@example.com']);

        $this->artisan('ava:set-username', ['email' => 'second@example.com', '--username' => 'TAKEN'])
            ->expectsOutputToContain('already taken')
            ->assertFailed();

        $this->assertNull($user->fresh()?->username);
    }

    public function test_user_can_keep_own_username(): void
    {
        $user = User::factory()->create(['email' => 'same@example.com', 'username' => 'same_name']);

        $this->artisan('ava:set-username', ['email' => 'same@example.com', '--username' => 'Same_Name'])
            ->assertSuccessful();

        $this->assertSame('same_name', $user->fresh()?->username);
    }
}
