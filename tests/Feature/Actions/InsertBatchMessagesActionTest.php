<?php

declare(strict_types=1);

use App\Actions\InsertBatchMessagesAction;
use App\Enums\SmsType;
use App\Models\Batch;
use App\Models\Message;
use Illuminate\Support\Facades\Date;

use function Pest\Laravel\assertDatabaseCount;

it('stamps messages with the exact batch created_at so reports select the same Timescale chunk', function (SmsType $type, ?string $expiresAt): void {
    $user = createUser();
    $createdAt = Date::parse('2026-12-01 08:30:00');

    $batch = Batch::factory()->for($user)->create([
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);

    $action = new InsertBatchMessagesAction;
    $action->handle(
        $batch,
        ['09121234567', '09131234568'],
        $type,
        $expiresAt === null ? null : Date::parse($expiresAt),
    );

    assertDatabaseCount(Message::class, 2);

    $messages = Message::query()->get();

    $messages->each(function (Message $message) use ($createdAt): void {
        expect($message->created_at?->equalTo($createdAt))
            ->toBeTrue();
    });
})->with([
    'normal' => [SmsType::Normal, null],
    'express' => [SmsType::Express, '2026-12-01 08:35:00'],
]);
