<?php

namespace App\Engine;

use RuntimeException;

/**
 * Finds the new items in a list a JSON API returns, for triggers that check
 * the list every few minutes. It remembers the IDs it has seen, so the first
 * check only notes what is already there, and so does the first check of a
 * different list, as when a placeholder in the address now reads another
 * value.
 */
class NewListItems
{
    /**
     * How many item IDs a check remembers, at the least. It never remembers
     * fewer than the list holds, so a long list can't start runs again.
     */
    public const MEMORY = 300;

    /**
     * The items of the list at $listPath in a decoded JSON answer, oldest
     * first, each with its ID, and how many the list has, counting those
     * without an ID, which are skipped.
     *
     * @param  string  $listPath  where the list is, in dot notation, or empty when the answer is the list
     * @param  string  $idPath  which field of an item identifies it, in dot notation
     * @return array{items: list<array{id: string, item: mixed}>, total: int}
     *
     * @throws RuntimeException when there is no list where $listPath says
     */
    public function find(mixed $answer, string $listPath, string $idPath, bool $newestFirst): array
    {
        $listPath = trim($listPath);
        $list = $listPath === '' ? $answer : data_get($answer, $listPath);

        if (! is_array($list) || ! array_is_list($list)) {
            throw new RuntimeException($listPath === '' ? __('imports.trigger.not_a_list') : __('imports.trigger.no_list_at', ['path' => $listPath]));
        }

        $items = [];

        foreach ($list as $item) {
            $id = is_array($item) && trim($idPath) !== '' ? data_get($item, trim($idPath)) : null;

            if (is_scalar($id) && (string) $id !== '') {
                $items[] = ['id' => (string) $id, 'item' => $item];
            }
        }

        return ['items' => $newestFirst ? array_reverse($items) : $items, 'total' => count($list)];
    }

    /**
     * The items not seen by earlier checks, and what to remember for the
     * next. The first check, and the first of a different list, find none.
     * A memory kept before lists were told apart takes this list as its own.
     *
     * @param  list<array{id: string, item: mixed}>  $items  oldest first
     * @param  array<string, mixed>|null  $memory  what the last check kept; null on the first
     * @param  string  $source  stands for the list checked, such as a hash of its address, so a different one is noticed
     * @return array{new: list<array{id: string, item: mixed}>, memory: array{seen: list<string>, source: string}}
     */
    public function since(array $items, ?array $memory, string $source): array
    {
        $ids = array_column($items, 'id');
        $first = $memory === null || (isset($memory['source']) && $memory['source'] !== $source);
        $seen = $first ? $ids : array_map('strval', (array) ($memory['seen'] ?? []));

        return [
            'new' => array_values(array_filter($items, fn (array $item) => ! in_array($item['id'], $seen, true))),
            'memory' => [
                'seen' => array_slice(array_values(array_unique([...$ids, ...$seen])), 0, max(self::MEMORY, count($ids))),
                'source' => $source,
            ],
        ];
    }

    /**
     * What Check now should point out about a list, if anything: that it is
     * empty, or that some of its items have no ID and would be skipped.
     */
    public function warning(int $total, int $kept, string $idPath): ?string
    {
        if ($total === 0) {
            return __('imports.trigger.nothing_listed');
        }

        if ($kept === 0) {
            return __('imports.trigger.no_item_has_an_id', ['total' => $total, 'path' => $idPath]);
        }

        if ($kept < $total) {
            return trans_choice('nodes.feed_trigger.some_items_skipped', $total - $kept, ['skipped' => $total - $kept, 'total' => $total, 'path' => $idPath]);
        }

        return null;
    }
}
