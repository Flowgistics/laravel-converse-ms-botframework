<?php

declare(strict_types=1);

namespace Flowgistics\ConverseMsBotframework;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\ActionRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\CardRenderer;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\Link;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\PlaceholderTokens;
use Laravel\Converse\Enums\ButtonStyle;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Routing\CallbackRegistry;

/**
 * @implements CardRenderer<array<int, array<string, mixed>>>
 * @implements ActionRenderer<array{input: array<string, mixed>|null, action: array<string, mixed>}>
 */
class AdaptiveCardRenderer implements ActionRenderer, CardRenderer
{
    public const string CONTENT_TYPE = 'application/vnd.microsoft.card.adaptive';

    /** The key of an Action.Submit's data that holds the clicked control. */
    public const string ACTION = 'converse_action';

    /** The key of an Action.Submit's data that holds the clicked button's value. */
    public const string VALUE = 'converse_value';

    /** The key of an Action.Submit's data that names the input holding the value. */
    public const string INPUT = 'converse_input';

    /** @see https://learn.microsoft.com/en-us/microsoftteams/platform/task-modules-and-cards/cards/cards-reference#adaptive-card */
    protected const string VERSION = '1.5';

    protected const string SCHEMA = 'http://adaptivecards.io/schemas/adaptive-card.json';

    /** @return array<string, mixed> */
    public static function render(Card $card): array
    {
        $card = Container::getInstance()->make(CallbackRegistry::class)->prepare($card, BotframeworkDriver::PLATFORM);

        if (array_key_exists(BotframeworkDriver::PLATFORM, $card->raw())) {
            return $card->raw()[BotframeworkDriver::PLATFORM];
        }

        $body = [];

        if ($card->title() !== null) {
            $body[] = ['type' => 'TextBlock', 'text' => $card->title(), 'size' => 'Large', 'weight' => 'Bolder', 'wrap' => true, 'style' => 'heading'];
        }

        if ($card->subtitle() !== null) {
            $body[] = ['type' => 'TextBlock', 'text' => $card->subtitle(), 'isSubtle' => true, 'wrap' => true, 'spacing' => 'None'];
        }

        $body = [...$body, ...new static()->elements($card->children())];

        if ($body === []) {
            throw new InvalidCardException('A Microsoft Teams card must contain visible content or actions.');
        }

        return [
            'type' => 'AdaptiveCard',
            '$schema' => static::SCHEMA,
            'version' => static::VERSION,
            'body' => $body,
            'msteams' => ['width' => 'Full'],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderText(Text $text): array
    {
        $blocks = [];
        $offset = 0;
        $content = PlaceholderTokens::strip($text->text());

        preg_match_all(PlaceholderTokens::FENCE, $content, $fences, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($fences as $fence) {
            $blocks[] = $this->textBlock(substr($content, $offset, $fence[0][1] - $offset));
            $blocks[] = $this->textBlock($fence[3][0], ['fontType' => 'Monospace']);
            $offset = $fence[0][1] + strlen($fence[0][0]);
        }

        $blocks[] = $this->textBlock(substr($content, $offset));

        return array_values(array_filter($blocks));
    }

    /** @return array<int, array<string, mixed>> */
    public function renderImage(Image $image): array
    {
        return [['type' => 'Image', 'url' => $image->url(), 'altText' => $image->alt() ?? 'Card image', 'size' => 'Auto']];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderDivider(Divider $divider): array
    {
        return [['type' => 'Container', 'separator' => true, 'spacing' => 'Medium', 'items' => []]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderLink(Link $link): array
    {
        return [['type' => 'TextBlock', 'text' => static::link($link->label(), $link->url()), 'wrap' => true]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderFields(Fields $fields): array
    {
        return [[
            'type' => 'FactSet',
            'facts' => $fields->children()
                ->map(fn (Field $field): array => ['title' => $field->label(), 'value' => $field->value()])
                ->values()
                ->all(),
        ]];
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @see https://adaptivecards.microsoft.com/?topic=Table
     */
    public function renderTable(Table $table): array
    {
        $row = fn (array $cells, bool $header = false): array => [
            'type' => 'TableRow',
            'cells' => array_map(fn (string $cell): array => [
                'type' => 'TableCell',
                'items' => [['type' => 'TextBlock', 'text' => $cell, 'wrap' => true, ...($header ? ['weight' => 'Bolder'] : [])]],
            ], array_values($cells)),
        ];

        return [
            ...($table->caption() === null ? [] : [['type' => 'TextBlock', 'text' => $table->caption(), 'weight' => 'Bolder', 'wrap' => true]]),
            [
                'type' => 'Table',
                'columns' => array_fill(0, count($table->headers()), ['width' => 1]),
                'firstRowAsHeaders' => true,
                'showGridLines' => true,
                'rows' => [$row($table->headers(), true), ...$table->rows()->map(fn (array $cells): array => $row($cells))->values()->all()],
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderSection(Section $section): array
    {
        $items = $this->elements($section->children());

        return $items === [] ? [] : [['type' => 'Container', 'items' => $items]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderActions(Actions $actions): array
    {
        $rendered = $actions->children()->map(fn (ActionElement $action): array => $action->renderWith($this));
        $inputs = $rendered->pluck('input')->filter()->values();

        $controls = $rendered->map(function (array $control) use ($inputs): array {
            if ($control['input'] !== null && $inputs->count() > 1) {
                $control['action']['title'] = $control['input']['label'] ?? $control['action']['title'];
            }

            return $control['action'];
        });

        return [...$inputs->all(), ['type' => 'ActionSet', 'actions' => $controls->all()]];
    }

    /** @return array{input: null, action: array<string, mixed>} */
    public function renderButton(Button $button): array
    {
        return ['input' => null, 'action' => [
            'type' => 'Action.Submit',
            'title' => $button->label(),
            'data' => [static::ACTION => $button->id(), ...($button->value() === null ? [] : [static::VALUE => $button->value()])],
            ...match ($button->style()) {
                ButtonStyle::Primary => ['style' => 'positive'],
                ButtonStyle::Danger => ['style' => 'destructive'],
                ButtonStyle::Default => [],
            },
        ]];
    }

    /** @return array{input: null, action: array<string, mixed>} */
    public function renderLinkButton(LinkButton $button): array
    {
        return ['input' => null, 'action' => ['type' => 'Action.OpenUrl', 'title' => $button->label(), 'url' => $button->url()]];
    }

    /** @return array{input: array<string, mixed>, action: array<string, mixed>} */
    public function renderSelect(Select $select): array
    {
        return $this->choiceSet($select, 'compact');
    }

    /** @return array{input: array<string, mixed>, action: array<string, mixed>} */
    public function renderRadioSelect(RadioSelect $select): array
    {
        return $this->choiceSet($select, 'expanded');
    }

    /**
     * Teams inputs never submit on their own, so each select gets a submit action of its own.
     *
     * @return array{input: array<string, mixed>, action: array<string, mixed>}
     */
    protected function choiceSet(Select $select, string $style): array
    {
        $id = static::inputId($select->id());

        return [
            'input' => [
                'type' => 'Input.ChoiceSet',
                'id' => $id,
                'style' => $style,
                'choices' => $select->options()->map(fn (Option $option): array => ['title' => $option->label(), 'value' => $option->value()])->values()->all(),
                ...($select->label() === null ? [] : ['label' => $select->label()]),
                ...($select->placeholder() === null ? [] : ['placeholder' => $select->placeholder()]),
            ],
            'action' => [
                'type' => 'Action.Submit',
                'title' => 'Submit',
                'data' => [static::ACTION => $select->id(), static::INPUT => $id],
            ],
        ];
    }

    public static function inputId(string $id): string
    {
        return 'converse_input_'.$id;
    }

    /**
     * @param  Collection<int, CardElement>  $elements
     * @return array<int, array<string, mixed>>
     */
    protected function elements(Collection $elements): array
    {
        return $elements->flatMap(fn (CardElement $element): array => $element->renderWith($this))->values()->all();
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    protected function textBlock(string $text, array $options = []): ?array
    {
        $text = trim($text, "\r\n");

        return Str::trim($text) === '' ? null : ['type' => 'TextBlock', 'text' => $text, 'wrap' => true, ...$options];
    }

    protected static function link(string $label, string $url): string
    {
        return '['.Str::remove(['[', ']'], $label).']('.strtr($url, ['(' => '%28', ')' => '%29', ' ' => '%20']).')';
    }
}
