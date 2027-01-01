<?php

declare(strict_types=1);

namespace App\Interfaces\MarketData\Types;

use App\Models\Split as SplitModel;
use DateTime;
use Illuminate\Support\Carbon;

class Split extends MarketDataType
{
    public function setSymbol(string $symbol): self
    {
        $this->items['symbol'] = $symbol;

        return $this;
    }

    public function getSymbol(): string
    {
        return $this->items['symbol'] ?? '';
    }

    /**
     * How many shares replace each getOldShares() shares: 4 in a 4-for-1 split, 1 in a 1-for-10 reverse split
     */
    public function setNewShares(int|float $newShares): self
    {
        $this->items['new_shares'] = (float) $newShares;

        return $this;
    }

    public function getNewShares(): float
    {
        return $this->items['new_shares'] ?? 1.0;
    }

    /**
     * How many shares are replaced by getNewShares() shares: 1 in a 4-for-1 split, 10 in a 1-for-10 reverse split
     */
    public function setOldShares(int|float $oldShares): self
    {
        $this->items['old_shares'] = (float) $oldShares;

        return $this;
    }

    public function getOldShares(): float
    {
        return $this->items['old_shares'] ?? 1.0;
    }

    /**
     * For sources that only give the split as one number (new shares for each old share). The two sides of
     * the ratio are worked out from it, so prefer setNewShares() and setOldShares() when the source has them.
     */
    public function setSplitAmount(int|float $splitAmount): self
    {
        [$newShares, $oldShares] = SplitModel::toRatio((float) $splitAmount);

        return $this->setNewShares($newShares)->setOldShares($oldShares);
    }

    public function getSplitAmount(): float
    {
        return $this->getOldShares() > 0 ? $this->getNewShares() / $this->getOldShares() : 0.0;
    }

    public function setDate(string|DateTime $date): self
    {
        $this->items['date'] = Carbon::parse($date)->format('Y-m-d H:i:s');

        return $this;
    }

    public function getDate(): ?DateTime
    {
        return $this->items['date'] ?? null;
    }
}
