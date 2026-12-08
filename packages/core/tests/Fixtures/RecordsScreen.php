<?php

declare(strict_types=1);

namespace Vanda\Tests\Fixtures;

use Vanda\Actions\Button;
use Vanda\Actions\ModalToggle;
use Vanda\Attributes\Action;
use Vanda\Attributes\Locked;
use Vanda\Fields\Input;
use Vanda\Fields\Repeater;
use Vanda\Fields\Switcher;
use Vanda\Layouts\Layout;
use Vanda\Layouts\Text;
use Vanda\Screen\Result;
use Vanda\Screen\Screen;

/**
 * A Repeater of records: blocks of a page, each edited in a modal, ordered in the list.
 */
final class RecordsScreen extends Screen
{
    /** @var list<array<string, mixed>> */
    public array $blocks = [
        ['uid' => 'a', 'type' => 'hero', 'title' => 'Hello', 'shown' => true],
        ['uid' => 'b', 'type' => 'text', 'title' => 'World', 'shown' => true],
    ];

    #[Locked]
    public ?string $editing = null;

    public string $editTitle = '';

    /** @var list<string> */
    public static array $copied = [];

    public function layout(): iterable
    {
        return [
            Repeater::make('blocks')
                ->label('Blocks')
                ->rowKey('uid')
                ->fields([Switcher::make('shown')->label('Shown')])
                ->summary(fn (array $block) => Text::make($block['type'].': '.$block['title']))
                ->rowActions(fn (array $block) => [
                    ModalToggle::make('Edit')->icon('pencil')->modal('block')->load($this->load(...), ['uid' => $block['uid']]),
                    Button::make('Copy')->action($this->copy(...), ['uid' => $block['uid']])->visible($block['type'] !== 'hero'),
                ]),
            Layout::modal('block', 'Block')
                ->schema([Input::make('editTitle')->label('Title')])
                ->buttons([Button::make('Done')->primary()->action($this->done(...))]),
        ];
    }

    #[Action(validate: false)]
    public function load(string $uid): Result
    {
        $this->editing = $uid;
        $this->editTitle = (string) collect($this->blocks)->firstWhere('uid', $uid)['title'];

        return Result::refresh()->openModal('block');
    }

    #[Action]
    public function done(): Result
    {
        $this->blocks = array_map(
            fn (array $block) => $block['uid'] === $this->editing ? [...$block, 'title' => $this->editTitle] : $block,
            $this->blocks,
        );

        return Result::refresh();
    }

    #[Action(validate: false)]
    public function copy(string $uid): Result
    {
        self::$copied[] = $uid;

        return Result::toast('Copied');
    }
}
