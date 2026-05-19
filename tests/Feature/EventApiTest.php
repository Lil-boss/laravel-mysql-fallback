<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_events(): void
    {
        Event::factory()->count(2)->create();

        $response = $this->getJson('/api/events');

        $response
            ->assertOk()
            ->assertJsonCount(2, 'data.data')
            ->assertJsonPath('data.data.0.user.name', fn (string $name) => filled($name));
    }

    public function test_it_creates_an_event(): void
    {
        $user = User::factory()->create();

        $response = $this->postJson('/api/events', [
            'user_id' => $user->id,
            'event_name' => 'Product Launch',
            'locations' => 'Dhaka',
            'guest_count' => 120,
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.user_id', $user->id)
            ->assertJsonPath('data.event_name', 'Product Launch')
            ->assertJsonPath('data.locations', 'Dhaka')
            ->assertJsonPath('data.guest_count', 120);

        $this->assertDatabaseHas('events', [
            'user_id' => $user->id,
            'event_name' => 'Product Launch',
            'locations' => 'Dhaka',
            'guest_count' => 120,
        ]);
    }

    public function test_it_shows_an_event(): void
    {
        $event = Event::factory()->create();

        $response = $this->getJson("/api/events/{$event->id}");

        $response
            ->assertOk()
            ->assertJsonPath('data.id', $event->id)
            ->assertJsonPath('data.user.id', $event->user_id);
    }

    public function test_it_updates_an_event(): void
    {
        $event = Event::factory()->create();
        $user = User::factory()->create();

        $response = $this->patchJson("/api/events/{$event->id}", [
            'user_id' => $user->id,
            'event_name' => 'Updated Event',
            'locations' => 'Chittagong',
            'guest_count' => 75,
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('data.user_id', $user->id)
            ->assertJsonPath('data.event_name', 'Updated Event')
            ->assertJsonPath('data.locations', 'Chittagong')
            ->assertJsonPath('data.guest_count', 75);
    }

    public function test_it_deletes_an_event(): void
    {
        $event = Event::factory()->create();

        $this->deleteJson("/api/events/{$event->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('events', [
            'id' => $event->id,
        ]);
    }

    public function test_it_validates_event_payloads(): void
    {
        $response = $this->postJson('/api/events', [
            'user_id' => 999,
            'event_name' => '',
            'locations' => '',
            'guest_count' => -1,
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['user_id', 'event_name', 'locations', 'guest_count']);
    }
}
