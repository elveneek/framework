<?php

declare(strict_types=1);

namespace Elveneek;

use Psr\Http\Message\ServerRequestInterface;
use View;

/** Re-read the page on submit. Clients supply only the permutation, never the values to write. */
final class ListOrder
{
    public static function save(array $order, ServerRequestInterface $request): array
    {
        if (!is_string($order['name'] ?? null) || !is_array($order['params'] ?? null)) {
            throw new InvalidListQuery();
        }
        foreach (['before', 'after'] as $key) {
            if (!is_array($order[$key] ?? null) || !array_is_list($order[$key])) {
                throw new InvalidListQuery();
            }
            foreach ($order[$key] as $id) {
                if ((!is_string($id) && !is_int($id)) || !preg_match('/^[1-9]\d*$/D', (string) $id)) {
                    throw new InvalidListQuery();
                }
            }
        }
        return DB::transaction(static function () use ($order, $request) {
            $list = AdminLists::build($order['name'], $order['params'], $request);
            $ids = array_map(static fn ($row) => (string) View::readPath($row, 'id'), $list->rows);
            $after = array_map('strval', $order['after']);
            if (!$list->canReorder || $ids !== array_map('strval', $order['before'])
                || count($ids) !== count($after) || count(array_unique($after)) !== count($ids) || array_diff($ids, $after)) {
                throw new InvalidListQuery();
            }

            $ranks = $list->ranks();
            if ($after === $ids) {
                return array_intersect_key($ranks, array_flip($ids));
            }
            $values = array_values($ranks);
            $offset = $list->page > 1 ? 1 : 0;
            if (in_array(null, $values, true) || count(array_unique($values)) < count($values)) {
                $ranks = $list->ranks(wholeList: true);
                $offset = ($list->page - 1) * $list->perPage;
                $values = range(1, count($ranks));
                if ($list->direction === 'desc') {
                    $values = array_reverse($values);
                }
            }
            $sequence = array_keys($ranks);
            if (array_map('strval', array_slice($sequence, $offset, count($ids))) !== $ids) {
                throw new InvalidListQuery();
            }
            array_splice($sequence, $offset, count($ids), $after);
            $changes = $result = [];
            foreach ($sequence as $i => $id) {
                if ((string) $ranks[$id] !== (string) $values[$i]) {
                    $changes[$id] = [$list->sort => $values[$i]];
                }
                if ($i >= $offset && $i < $offset + count($ids)) {
                    $result[$id] = $values[$i];
                }
            }
            if ($changes) {
                AdminSave::call([$list->definition->table => $changes], d()->adminWriteFields, d()->adminRelations, d()->validateAdminRecord);
            }
            return $result;
        });
    }
}
