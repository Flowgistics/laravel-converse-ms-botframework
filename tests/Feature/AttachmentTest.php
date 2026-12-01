<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Attachment;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    $this->driver = Converse::connection('teams');
    $this->thread = new Thread('teams', 'a:1PersonalConversationId', directMessage: true);
});

it('downloads shared files from their pre-authenticated SharePoint url', function (): void {
    fakeBotframework(['contoso-my.sharepoint.com/*' => Http::response('%PDF-1.7')]);

    [$message] = iterator_to_array($this->driver->events(activity('file_message')), false);

    expect($this->driver->downloadAttachment($message->attachments()->first(), 1024, 5))->toBe('%PDF-1.7');

    Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'sharepoint.com') && ! $request->hasHeader('Authorization'));
    Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'login.microsoftonline.com'));
});

it('downloads pasted images with the bot token', function (): void {
    fakeBotframework(['smba.trafficmanager.net/*/v3/attachments/*' => Http::response('png-bytes')]);

    [$message] = iterator_to_array($this->driver->events(activity('file_message')), false);

    expect($this->driver->downloadAttachment($message->attachments()->last(), 1024, 5))->toBe('png-bytes');

    Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/v3/attachments/') && $request->hasHeader('Authorization', 'Bearer bot-token'));
});

it('refuses to download attachments from untrusted hosts', function (string $url): void {
    Http::fake();

    expect(fn () => $this->driver->downloadAttachment(Attachment::fromUrl($url, 'file.png', 'image/png'), 1024, 5))
        ->toThrow(AttachmentException::class, 'untrusted host');

    Http::assertNothingSent();
})->with([
    'another host' => 'https://evil.example.com/file.png',
    'plain http' => 'http://smba.trafficmanager.net/v3/attachments/1/views/original',
    'lookalike' => 'https://sharepoint.com.evil.example.com/file.png',
]);

it('sends images inline', function (): void {
    fakeBotframework();

    $this->driver->sendAttachment($this->thread, Attachment::fromContents('png-bytes', 'chart.png', 'image/png'), Markdown::make('**Weekly** chart'));

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/activities')
        && $request['text'] === '**Weekly** chart'
        && $request['attachments'] === [[
            'contentType' => 'image/png',
            'contentUrl' => 'data:image/png;base64,'.base64_encode('png-bytes'),
            'name' => 'chart.png',
        ]]);
});

it('sends remote images by url', function (): void {
    fakeBotframework();

    $this->driver->sendAttachment($this->thread, Attachment::fromUrl('https://example.com/chart.png', 'chart.png', 'image/png'));

    Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/activities')
        && $request->data() === ['type' => 'message', 'attachments' => [[
            'contentType' => 'image/png',
            'contentUrl' => 'https://example.com/chart.png',
            'name' => 'chart.png',
        ]]]);
});

it('refuses inline images larger than Teams accepts', function (): void {
    Http::fake();

    expect(fn () => $this->driver->sendAttachment($this->thread, Attachment::fromContents(str_repeat('a', 1048577), 'huge.png', 'image/png')))
        ->toThrow(AttachmentException::class, 'up to 1 MB');
});

it('shares other remote files as a download card', function (): void {
    fakeBotframework();

    $attachment = Attachment::fromUrl('https://files.example.com/report.pdf', 'report.pdf', 'application/pdf');

    expect($attachment->type())->toBe(AttachmentType::Document);

    $this->driver->sendAttachment($this->thread, $attachment, 'Here is the report');

    Http::assertSent(function (ClientRequest $request): bool {
        if (! str_ends_with($request->url(), '/activities')) {
            return false;
        }

        $card = $request['attachments'][0]['content'];

        return $request['summary'] === 'Here is the report'
            && $card['body'][0]['text'] === 'report.pdf'
            && $card['body'][1]['actions'][0] === ['type' => 'Action.OpenUrl', 'title' => 'Download report.pdf', 'url' => 'https://files.example.com/report.pdf'];
    });
});

it('cannot upload other files', function (): void {
    Http::fake();

    expect(fn () => $this->driver->sendAttachment($this->thread, Attachment::fromContents('%PDF', 'report.pdf', 'application/pdf')))
        ->toThrow(AttachmentException::class, 'only send images inline');

    Http::assertNothingSent();
});
