<?php

declare(strict_types=1);

use Symfony\Component\HttpKernel\Exception\HttpException;
use Vanda\Fields\Repeater;
use Vanda\Layouts\Text;
use Vanda\Panel;
use Vanda\Tests\Fixtures\RecordsScreen;
use Vanda\Tests\Fixtures\User;
use Vanda\VandaException;

beforeEach(function () {
    RecordsScreen::$copied = [];
    $this->actingAs(User::query()->create(['name' => 'Anna', 'email' => 'anna@example.com']));
});

it('takes the order and the fields of record rows from the browser and the rest from the server', function () {
    Panel::test(RecordsScreen::class)
        ->tamper('blocks', [
            ['uid' => 'b', 'type' => 'hacked', 'title' => 'Changed', 'shown' => false],
            ['uid' => 'a', 'type' => 'hero', 'title' => 'Hello', 'shown' => true],
        ])
        ->assertSet('blocks', [
            ['uid' => 'b', 'type' => 'text', 'title' => 'World', 'shown' => false],
            ['uid' => 'a', 'type' => 'hero', 'title' => 'Hello', 'shown' => true],
        ]);
});

it('drops record rows the server did not give and copies of a row', function () {
    Panel::test(RecordsScreen::class)
        ->tamper('blocks', [
            ['uid' => 'a', 'title' => 'Hello'],
            ['uid' => 'a', 'title' => 'Copy'],
            ['uid' => 'z', 'type' => 'text', 'title' => 'New'],
            ['title' => 'No key'],
        ])
        ->assertSet('blocks', [['uid' => 'a', 'type' => 'hero', 'title' => 'Hello', 'shown' => true]]);
});

it('lets the browser remove record rows', function () {
    Panel::test(RecordsScreen::class)
        ->set('blocks', [['uid' => 'b', 'type' => 'text', 'title' => 'World', 'shown' => true]])
        ->assertSet('blocks', [['uid' => 'b', 'type' => 'text', 'title' => 'World', 'shown' => true]]);
});

it('draws a summary and buttons for every record row by its key', function () {
    Panel::test(RecordsScreen::class)->assertNode('blocks', function (array $node) {
        expect($node['rowKey'])->toBe('uid')
            ->and(array_keys($node['records']))->toBe(['a', 'b'])
            ->and($node['records']['a']['summary'])->toMatchArray(['type' => 'text', 'id' => 'blocks.a.summary', 'text' => 'hero: Hello'])
            ->and(array_column($node['records']['a']['actions'], 'label'))->toBe(['Edit'])
            ->and(array_column($node['records']['b']['actions'], 'label'))->toBe(['Edit', 'Copy'])
            ->and($node['records']['b']['actions'][1]['id'])->toBe('blocks.b.actions.1');

        return true;
    });
});

it('runs a row button with the key of its row and refuses one the row does not draw', function () {
    $screen = Panel::test(RecordsScreen::class)
        ->call('copy', ['uid' => 'b'])
        ->assertToast('Copied');

    expect(RecordsScreen::$copied)->toBe(['b']);

    // the hero row draws no «Copy»
    expect(fn () => $screen->call('copy', ['uid' => 'a']))->toThrow(HttpException::class);
});

it('loads a record row into a modal by its key, even after the row was moved', function () {
    Panel::test(RecordsScreen::class)
        ->set('blocks', [
            ['uid' => 'b', 'type' => 'text', 'title' => 'World', 'shown' => true],
            ['uid' => 'a', 'type' => 'hero', 'title' => 'Hello', 'shown' => true],
        ])
        ->call('load', ['uid' => 'a'])
        ->assertSet('editTitle', 'Hello')
        ->set('editTitle', 'Hi')
        ->call('done')
        ->assertSet('blocks.1.title', 'Hi')
        ->assertSet('blocks.0.title', 'World');
});

it('needs a row key for a summary or row buttons', function () {
    Repeater::make('rows')->summary(fn (array $row) => Text::make('x'))
        ->toSchema(new Vanda\Schema\SchemaContext(new RecordsScreen, ['rows' => [['a' => 1]]]));
})->throws(VandaException::class, 'Repeater [rows] has ->summary() or ->rowActions() without ->rowKey()');
