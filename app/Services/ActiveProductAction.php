<?php

namespace App\Services;

use App\Models\Back\Marketing\Action;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ActiveProductAction
{
    public function actions(): Collection
    {
        return Action::query()->where('group', 'all')->where('status', 1)
            ->where(function ($query) {
                $query->whereNull('date_start')->orWhere('date_start', '<=', now());
            })
            ->where(function ($query) {
                $query->whereNull('date_end')->orWhere('date_end', '>=', now());
            })
            ->orderByDesc('updated_at')->orderByDesc('id')->get();
    }

    public function apply(Model $product, ?Collection $actions = null): void
    {
        if ((float) $product->price <= 0) {
            return;
        }

        foreach ($actions ?? $this->actions() as $action) {
            $hasLockedPrice = $product->special_lock
                && (float) $product->special > 0
                && (float) $product->special < (float) $product->price;
            if ($hasLockedPrice && (int) $product->action_id !== (int) $action->id) {
                return;
            }

            $range = $action->data ?? [];
            $links = json_decode($action->links, true) ?: ['all'];
            if (($links[0] !== 'all' && in_array($product->publisher_id, $links))
                || (isset($range['min']) && $product->price <= $range['min'])
                || (isset($range['max']) && $product->price >= $range['max'])) {
                continue;
            }

            $special = $action->type === 'F'
                ? $product->price - $action->discount
                : $product->price * (1 - $action->discount / 100);

            $product->forceFill([
                'special' => round(max(0, $special), 2),
                'action_id' => $action->id,
                'special_from' => $action->date_start,
                'special_to' => $action->date_end,
                'special_lock' => $action->lock,
            ]);

            return;
        }
    }
}
