<?php

declare(strict_types=1);

use Flowgistics\ConverseMsBotframework\AdaptiveCardRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\Link;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

it('renders an adaptive card with a title and subtitle', function (): void {
    expect(AdaptiveCardRenderer::render(Card::make('Release 2.0')->withSubtitle('Shipped today')))->toBe([
        'type' => 'AdaptiveCard',
        '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
        'version' => '1.5',
        'body' => [
            ['type' => 'TextBlock', 'text' => 'Release 2.0', 'size' => 'Large', 'weight' => 'Bolder', 'wrap' => true, 'style' => 'heading'],
            ['type' => 'TextBlock', 'text' => 'Shipped today', 'isSubtle' => true, 'wrap' => true, 'spacing' => 'None'],
        ],
        'msteams' => ['width' => 'Full'],
    ]);
});

it('renders text, images, dividers and links', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->withChildren(
        Text::make('**Bold** text'),
        Image::make('https://example.com/chart.png', 'Chart'),
        Divider::make(),
        Link::make('The [docs]', 'https://example.com/docs (v2)'),
    ))['body'];

    expect($body)->toBe([
        ['type' => 'TextBlock', 'text' => '**Bold** text', 'wrap' => true],
        ['type' => 'Image', 'url' => 'https://example.com/chart.png', 'altText' => 'Chart', 'size' => 'Auto'],
        ['type' => 'Container', 'separator' => true, 'spacing' => 'Medium', 'items' => []],
        ['type' => 'TextBlock', 'text' => '[The docs](https://example.com/docs%20%28v2%29)', 'wrap' => true],
    ]);
});

it('renders fenced code as monospace text', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->withChildren(
        Text::make("**command**\n```bash\nphp artisan migrate\n```\nThen restart."),
    ))['body'];

    expect($body)->toBe([
        ['type' => 'TextBlock', 'text' => '**command**', 'wrap' => true],
        ['type' => 'TextBlock', 'text' => 'php artisan migrate', 'wrap' => true, 'fontType' => 'Monospace'],
        ['type' => 'TextBlock', 'text' => 'Then restart.', 'wrap' => true],
    ]);
});

it('renders fields as a fact set', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->withChildren(
        Fields::make(Field::make('Status', 'Open'), Field::make('Owner', 'Ada')),
    ))['body'];

    expect($body)->toBe([[
        'type' => 'FactSet',
        'facts' => [['title' => 'Status', 'value' => 'Open'], ['title' => 'Owner', 'value' => 'Ada']],
    ]]);
});

it('renders tables', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->withChildren(
        Table::make()->withHeaders(['Name', 'Role'])->row(['Ada', 'Engineer'])->withCaption('Team'),
    ))['body'];

    $cell = fn (string $text, bool $bold = false): array => ['type' => 'TableCell', 'items' => [['type' => 'TextBlock', 'text' => $text, 'wrap' => true, ...($bold ? ['weight' => 'Bolder'] : [])]]];

    expect($body)->toBe([
        ['type' => 'TextBlock', 'text' => 'Team', 'weight' => 'Bolder', 'wrap' => true],
        [
            'type' => 'Table',
            'columns' => [['width' => 1], ['width' => 1]],
            'firstRowAsHeaders' => true,
            'showGridLines' => true,
            'rows' => [
                ['type' => 'TableRow', 'cells' => [$cell('Name', true), $cell('Role', true)]],
                ['type' => 'TableRow', 'cells' => [$cell('Ada'), $cell('Engineer')]],
            ],
        ],
    ]);
});

it('renders sections as containers', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->withChildren(Section::make(Text::make('Inside'))))['body'];

    expect($body)->toBe([['type' => 'Container', 'items' => [['type' => 'TextBlock', 'text' => 'Inside', 'wrap' => true]]]]);
});

it('renders buttons as submit and open url actions', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->withChildren(Actions::make(
        Button::make('approve')->withLabel('Approve')->withValue('token-1')->primary(),
        Button::make('reject')->withLabel('Reject')->danger(),
        Button::make('later')->withLabel('Later'),
        LinkButton::make('Open', 'https://example.com'),
    )))['body'];

    expect($body)->toBe([[
        'type' => 'ActionSet',
        'actions' => [
            ['type' => 'Action.Submit', 'title' => 'Approve', 'data' => ['converse_action' => 'approve', 'converse_value' => 'token-1'], 'style' => 'positive'],
            ['type' => 'Action.Submit', 'title' => 'Reject', 'data' => ['converse_action' => 'reject'], 'style' => 'destructive'],
            ['type' => 'Action.Submit', 'title' => 'Later', 'data' => ['converse_action' => 'later']],
            ['type' => 'Action.OpenUrl', 'title' => 'Open', 'url' => 'https://example.com'],
        ],
    ]]);
});

it('renders selects as choice sets with their own submit action', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->withChildren(Actions::make(
        Select::make('priority')->withLabel('Priority')->withPlaceholder('Pick one')->option('High', 'high')->option('Low', 'low'),
    )))['body'];

    expect($body)->toBe([
        [
            'type' => 'Input.ChoiceSet',
            'id' => 'converse_input_priority',
            'style' => 'compact',
            'choices' => [['title' => 'High', 'value' => 'high'], ['title' => 'Low', 'value' => 'low']],
            'label' => 'Priority',
            'placeholder' => 'Pick one',
        ],
        ['type' => 'ActionSet', 'actions' => [
            ['type' => 'Action.Submit', 'title' => 'Submit', 'data' => ['converse_action' => 'priority', 'converse_input' => 'converse_input_priority']],
        ]],
    ]);
});

it('names the submit actions of several selects after their labels', function (): void {
    $body = AdaptiveCardRenderer::render(Card::make()->withChildren(Actions::make(
        Select::make('priority')->withLabel('Priority')->option('High', 'high'),
        RadioSelect::make('size')->option('Small', 's'),
    )))['body'];

    expect($body[1]['style'])->toBe('expanded')
        ->and(array_column($body[2]['actions'], 'title'))->toBe(['Priority', 'Submit']);
});

it('sends raw adaptive cards as they are', function (): void {
    $raw = ['type' => 'AdaptiveCard', 'version' => '1.6', 'body' => []];

    expect(AdaptiveCardRenderer::render(Card::make('Fallback')->withRaw('botframework', $raw)))->toBe($raw);
});

it('rejects empty cards', function (): void {
    AdaptiveCardRenderer::render(Card::make());
})->throws(InvalidCardException::class, 'must contain visible content or actions');

it('registers callback buttons before rendering them', function (): void {
    config()->set('converse.callbacks.signing_secret', 'secret');

    $card = Card::make('Deploy')->withChildren(Actions::make(
        Button::make('deploy')->withLabel('Deploy')->withCallbackUrl('https://example.com/deploy'),
    ));

    $rendered = app(ThreadContext::class)->for(new Thread('teams', 'a:1PersonalConversationId'), fn (): array => AdaptiveCardRenderer::render($card));

    expect($rendered['body'][1]['actions'][0]['data']['converse_value'])->toStartWith('__cb:');
});
