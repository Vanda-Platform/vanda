<?php

declare(strict_types=1);

namespace Vanda\Fields;

use Closure;
use Vanda\Schema\Node;
use Vanda\Schema\SchemaContext;
use Vanda\VandaException;

/**
 * A list of rows with the same fields. Child paths are relative to a row:
 *
 *     Repeater::make('form.specs')
 *         ->fields([Input::make('name')->label('Name')->rules('required'), Input::make('value')->label('Value')])
 *         ->addLabel('Add a spec')
 *
 * How rows are drawn follows from the fields (see resolvedLayout()). In a List, Enter adds the next row
 * and Backspace in an empty one removes it. A Block's header names it by its first text field, folds it
 * (->collapsed() starts folded), and its «⋯» duplicates it, adds a row below or moves it. Rows move by
 * their grip too (mouse, finger, arrow keys); a removed filled row comes back with «Вернуть».
 *
 * The value is a list: [['name' => 'Weight', 'value' => '1 kg'], ...]. Child rules
 * are validated for every row ("form.specs.*.name"), and every child cleans its own value
 * (RichText, Upload, Select), so an Upload works inside a row too.
 *
 * Rows the server keeps (the blocks of a page, each edited in a modal) are records: ->rowKey() names
 * the key of a row, ->summary() draws a row and ->rowActions() gives it buttons. The browser then
 * only reorders and removes them:
 *
 *     Repeater::make('form.blocks')
 *         ->rowKey('uid')
 *         ->summary(fn (array $block) => Layout::view('admin.block-row', ['block' => $block]))
 *         ->rowActions(fn (array $block) => [
 *             ModalToggle::make('Изменить')->icon('pencil')->modal('block')->load($this->loadBlock(...), ['uid' => $block['uid']]),
 *         ])
 */
final class Repeater extends Field
{
    /** @var list<Field> */
    private array $fields = [];

    private string $addLabel = 'Add';

    private ?int $max = null;

    private ?RepeaterLayout $layout = null;

    private ?string $itemLabel = null;

    private bool $collapsed = false;

    private ?string $rowKey = null;

    private ?Closure $summary = null;

    private ?Closure $rowActions = null;

    public function type(): string
    {
        return 'repeater';
    }

    /**
     * @param list<Field> $fields fields with paths relative to the row
     */
    public function fields(array $fields): static
    {
        $this->fields = array_values($fields);

        return $this;
    }

    /**
     * @return list<Field>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function addLabel(string $label): static
    {
        $this->addLabel = $label;

        return $this;
    }

    public function max(int $rows): static
    {
        $this->max = $rows;

        return $this;
    }

    /**
     * How rows are drawn; by default chosen from the fields (see RepeaterLayout).
     *
     *     Repeater::make('form.slides')->layout(RepeaterLayout::Blocks)
     */
    public function layout(RepeaterLayout $layout): static
    {
        $this->layout = $layout;

        return $this;
    }

    /**
     * Rows as a table with the labels as column headers (see Matrix), for short values.
     * The same as ->layout(RepeaterLayout::Table).
     */
    public function table(bool $table = true): static
    {
        $this->layout = $table ? RepeaterLayout::Table : null;

        return $this;
    }

    /**
     * The name of one row in the Blocks layout: "Вариант" gives "Вариант 1", "Вариант 2".
     */
    public function itemLabel(string $label): static
    {
        $this->itemLabel = $label;

        return $this;
    }

    /**
     * Blocks open folded, each a line with its name and the value of its first text field
     * ("День 2 · Практика"), for long rows in long lists. A block with an error and a new one open
     * by themselves; the user folds and unfolds any of them, or all at once.
     *
     *     Repeater::make('form.program')->itemLabel('День')->collapsed()->fields([...])
     */
    public function collapsed(bool $collapsed = true): static
    {
        $this->collapsed = $collapsed;

        return $this;
    }

    /**
     * Rows are records the server keeps, each with a key under this name, unique in the list
     * (`uid`, an id). The browser may reorder and remove them and edit only their ->fields();
     * the rest of a row comes from the server by its key, and a row with a key the server did not
     * give is dropped. Rows are added by an #[Action], so the list has no «Добавить», «Дублировать»
     * or «Добавить ниже». Needed by ->summary() and ->rowActions(): their nodes follow a row by its key.
     */
    public function rowKey(string $key): static
    {
        $this->rowKey = $key;

        return $this;
    }

    /**
     * What a record row shows, built on the server for every row: a block of text, a picture,
     * a Layout::view(). It stands where a block's «№ 1» header would.
     *
     *     ->summary(fn (array $row) => Text::make($row['title']))
     *
     * @param Closure(array<string, mixed> $row): ?Node $summary
     */
    public function summary(Closure $summary): static
    {
        $this->summary = $summary;

        return $this;
    }

    /**
     * Buttons at the end of a record row, built on the server for every row: a ModalToggle that
     * ->load()s the row into a modal, a Button whose #[Action] takes the row's key. Give them the
     * key, not the row's number: the user may have moved the row since the page was built.
     *
     * @param Closure(array<string, mixed> $row): list<Node> $actions
     */
    public function rowActions(Closure $actions): static
    {
        $this->rowActions = $actions;

        return $this;
    }

    /**
     * The layout in use: the one set, or one field → List, up to four short fields → Table,
     * otherwise Blocks.
     */
    public function resolvedLayout(): RepeaterLayout
    {
        if ($this->layout !== null) {
            return $this->layout;
        }

        $short = array_filter($this->fields, static fn (Field $field) => self::isShort($field));

        return match (true) {
            $this->fields === [] => RepeaterLayout::Blocks,
            count($this->fields) === 1 && $short !== [] => RepeaterLayout::List,
            count($this->fields) <= 4 && count($short) === count($this->fields) => RepeaterLayout::Table,
            default => RepeaterLayout::Blocks,
        };
    }

    /**
     * A field that fits one line of a table or a list.
     */
    private static function isShort(Field $field): bool
    {
        return match (true) {
            $field instanceof Select, $field instanceof Relation => ! $field->isMultiple(),
            default => $field instanceof Input || $field instanceof DateTimer || $field instanceof Switcher
                || $field instanceof CheckBox || $field instanceof Color || $field instanceof Label,
        };
    }

    /**
     * Keeps only the child paths of every row; anything else from the browser is dropped.
     * Record rows (->rowKey()) are the server's rows in the browser's order, with the browser's
     * values of the fields only.
     *
     * @return list<array<string, mixed>>
     */
    public function sanitize(mixed $value, mixed $current = null): array
    {
        $before = is_array($current) ? array_values($current) : [];

        if ($this->rowKey !== null) {
            return $this->sanitizeRecords(is_array($value) ? array_values($value) : [], $before);
        }

        $rows = [];

        foreach (is_array($value) ? array_values($value) : [] as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $clean = [];
            foreach ($this->fields as $field) {
                $item = data_get($row, $field->path());
                if ($field->isEditable() && $item !== null) {
                    data_set($clean, $field->path(), $field->sanitize($item, $this->previous($field, $before, $index)));
                }
            }
            $rows[] = $clean;
        }

        return $this->max === null ? $rows : array_slice($rows, 0, $this->max);
    }

    protected function fieldProperties(SchemaContext $context): array
    {
        $rows = array_values((array) data_get($context->state, $this->path()));

        if ($this->rowKey === null && ($this->summary !== null || $this->rowActions !== null)) {
            throw new VandaException("Repeater [{$this->path()}] has ->summary() or ->rowActions() without ->rowKey(): give its rows a key (->rowKey('uid')), so a row's nodes follow it when the user moves it.");
        }

        return [
            'fields' => array_map(function (Field $field) use ($context, $rows): array {
                $schema = $field->toSchema($context);
                if ($field instanceof Upload) {
                    // One template serves every row, so it describes the files of all of them.
                    $schema['files'] = $field->describe($this->everyRow($field, $rows));
                }

                return $schema;
            }, $this->fields),
            'addLabel' => $this->addLabel,
            'max' => $this->max,
            'layout' => $this->resolvedLayout()->value,
            'itemLabel' => $this->itemLabel,
            'collapsed' => $this->collapsed,
            'rowKey' => $this->rowKey,
            'records' => $this->records($context, $rows),
        ];
    }

    /**
     * @param list<mixed> $value rows from the browser
     * @param list<mixed> $before rows the server had
     * @return list<array<string, mixed>>
     */
    private function sanitizeRecords(array $value, array $before): array
    {
        $server = [];
        foreach ($before as $row) {
            $key = is_array($row) ? $this->keyOf($row) : null;
            if ($key !== null) {
                $server[$key] ??= $row;
            }
        }

        $rows = [];
        foreach ($value as $row) {
            $key = is_array($row) ? $this->keyOf($row) : null;
            // a key the server did not give, or one already taken (a row cannot be copied in the browser)
            if ($key === null || ! isset($server[$key])) {
                continue;
            }

            $clean = $server[$key];
            unset($server[$key]);

            foreach ($this->fields as $field) {
                $item = data_get($row, $field->path());
                if ($field->isEditable() && $item !== null) {
                    data_set($clean, $field->path(), $field->sanitize($item, data_get($clean, $field->path())));
                }
            }
            $rows[] = $clean;
        }

        return $this->max === null ? $rows : array_slice($rows, 0, $this->max);
    }

    /**
     * The nodes of every record row by its key: `summary` and `actions`.
     *
     * @param list<mixed> $rows
     * @return array<string, array<string, mixed>>|null
     */
    private function records(SchemaContext $context, array $rows): ?array
    {
        if ($this->rowKey === null || ($this->summary === null && $this->rowActions === null)) {
            return null;
        }

        $id = $this->getId() ?? $this->path();
        $records = [];

        foreach ($rows as $row) {
            $key = is_array($row) ? $this->keyOf($row) : null;
            if ($key === null || isset($records[$key])) {
                continue;
            }

            $entry = [];
            $summary = $this->summary !== null ? ($this->summary)($row) : null;
            if ($summary instanceof Node && $summary->isVisible()) {
                $entry['summary'] = $summary->id($id.'.'.$key.'.summary')->toSchema($context);
            }

            if ($this->rowActions !== null) {
                $actions = [];
                foreach (array_values(($this->rowActions)($row)) as $index => $action) {
                    if ($action instanceof Node && $action->isVisible()) {
                        $actions[] = $action->id($id.'.'.$key.'.actions.'.$index)->toSchema($context);
                    }
                }
                $entry['actions'] = $actions;
            }

            $records[$key] = $entry;
        }

        return $records;
    }

    /**
     * @param array<mixed> $row
     */
    private function keyOf(array $row): ?string
    {
        $key = data_get($row, (string) $this->rowKey);

        return is_string($key) || is_int($key) ? (string) $key : null;
    }

    /**
     * A child's value before this request: the same row's, or for an Upload the files of
     * every row, so a file stays when its row is moved.
     *
     * @param list<mixed> $rows
     */
    private function previous(Field $field, array $rows, int $index): mixed
    {
        return $field instanceof Upload ? $this->everyRow($field, $rows) : data_get($rows[$index] ?? [], $field->path());
    }

    /**
     * @param list<mixed> $rows
     * @return list<mixed>
     */
    private function everyRow(Field $field, array $rows): array
    {
        return array_merge(...array_map(static fn ($row) => (array) data_get($row, $field->path()), $rows));
    }
}
