<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Study\ClozePilot\ClozePilotConflict;

final class ClozeOfflineReceiptIdentity
{
    public static function existing(ClozeOfflineLease $lease, array $input): ?ClozeOfflineReceipt
    {
        $receipt = ClozeOfflineReceipt::query()->find($input['id']);
        if ($receipt === null) {
            return null;
        }
        abort_unless($receipt->user_id === $lease->user_id, 404);
        if ($receipt->lease_id !== $lease->id || $receipt->input_hash !== self::hash($input)) {
            throw new ClozePilotConflict('offline_event_changed', 'An offline event identity cannot be reused for different content.');
        }

        return $receipt;
    }

    public static function hash(array $input): string
    {
        return hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    }

    public static function save(ClozeOfflineLease $lease, array $input, array $outcome): ClozeOfflineReceipt
    {
        $receipt = new ClozeOfflineReceipt;
        $receipt->forceFill(['id' => $input['id'], 'user_id' => $lease->user_id, 'lease_id' => $lease->id,
            'input_hash' => self::hash($input), 'input' => $input, 'outcome' => $outcome, 'created_at' => now()]);
        $receipt->saveOrFail();

        return $receipt;
    }
}
