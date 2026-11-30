<?php

use App\Enums\CreditTransactionType;
use App\Models\User;
use Illuminate\Support\Facades\Http;

test('buying credits adds a purchase to the ledger', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('credits.index'))
        ->post(route('credits.store'), ['amount' => 10])
        ->assertRedirect(route('credits.index'));

    expect($user->refresh()->balance_nanos)->toBe(10_000_000_000)
        ->and($user->creditTransactions()->sole()->type)->toBe(CreditTransactionType::Purchase);
});

test('only the offered credit packs can be bought', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('credits.store'), ['amount' => 1_000_000])
        ->assertSessionHasErrors(['amount' => 'The selected amount is invalid.']);

    expect($user->refresh()->balance_nanos)->toBe(0);
});

test('cost estimates do not use up the credit purchase rate limit', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(pixelforgePricing())]);
    $user = User::factory()->create();

    foreach (range(1, 15) as $attempt) {
        $this->actingAs($user)
            ->postJson(route('generations.estimate'), [
                'prompt' => 'A lighthouse at dawn',
                'size' => '1024x1024',
                'quality' => 'medium',
                'reference_image_count' => 0,
            ])
            ->assertOk();
    }

    $this->actingAs($user)
        ->post(route('credits.store'), ['amount' => 5])
        ->assertRedirect();

    expect($user->refresh()->balance_nanos)->toBe(5_000_000_000);
});

test('credit purchases are limited to ten a minute per user', function () {
    $user = User::factory()->create();

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($user)->post(route('credits.store'), ['amount' => 5])->assertRedirect();
    }

    $this->actingAs($user)
        ->post(route('credits.store'), ['amount' => 5])
        ->assertTooManyRequests();

    expect($user->refresh()->balance_nanos)->toBe(50_000_000_000);
});
