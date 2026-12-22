<?php

namespace App\Models\Concerns;

use LogicException;

/** ORM guard for immutable commerce facts. Status/payment lifecycle fields remain editable. */
trait ProtectsMarketSnapshot
{
    protected function protectMarketFacts(string $snapshot, array $facts): void
    {
        // No backfilling previous orders, swapping, or clearing snapshots via the normal ORM.
        if ($this->isDirty($snapshot)) {
            throw new LogicException('A market snapshot may only be assigned when the row is first created.');
        }
        if (! $this->isDirty($facts)) {
            return;
        }

        $original = $this->getRawOriginal();
        // For partial selects, check only presence without loading/decrypting the historical snapshot.
        // A DB predating this additive migration must retain ordinary legacy update behavior.
        $marked = array_key_exists($snapshot, $original)
            ? $original[$snapshot] !== null
            : ($this->getConnection()->getSchemaBuilder()->hasColumn($this->getTable(), $snapshot)
                && $this->newQueryWithoutScopes()->whereKey($this->getKey())->whereNotNull($snapshot)->exists());
        if ($marked) {
            throw new LogicException('Market-order financial and identity facts cannot be edited after creation.');
        }
    }
}
