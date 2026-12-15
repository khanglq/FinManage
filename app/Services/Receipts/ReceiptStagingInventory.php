<?php

namespace App\Services\Receipts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Reports retained staging objects; it never deletes or changes them. */
final class ReceiptStagingInventory
{
    public function __construct(private readonly ReceiptStagingStore $store, private readonly ReceiptStagingFeature $feature) {}

    /** @return list<array<string, mixed>> */
    public function items(): array
    {
        $this->feature->assertAvailable();
        $disk = Storage::disk('local');
        $manifests = $disk->allFiles('receipt-staging/manifests');
        $objects = $disk->allFiles('receipt-staging/objects');
        sort($manifests);
        sort($objects);
        $results = [];
        $seen = [];
        foreach ($manifests as $manifest) {
            $base = basename($manifest);
            $id = str_ends_with($base, '.json') ? substr($base, 0, -5) : $base;
            $seen[$id] = true;
            if (! Str::isUuid($id) || $manifest !== 'receipt-staging/manifests/'.$id.'.json') {
                $results[] = ['id' => $id, 'state' => 'invalid'];

                continue;
            }
            $object = DB::table('receipt_objects')->where('id', $id)->first();
            $stage = $this->store->describe($id, $object !== null);
            $state = $stage['state'];
            if ($object && $state !== 'invalid' && ($object->storage_path !== $stage['storage_path']
                || $object->file_digest !== $stage['file_digest'] || (int) $object->file_size !== $stage['file_size']
                || (int) $object->finance_scope_id !== $stage['finance_scope_id'] || (int) $object->transaction_id !== $stage['transaction_id'])) {
                $state = 'mismatch';
            }
            if ($object && $state === 'linked' && ! DB::table('transactions')->where('id', $object->transaction_id)
                ->where('finance_scope_id', $object->finance_scope_id)->where('receipt_path', $object->storage_path)->exists()) {
                $state = 'retained';
            }
            $results[] = ['id' => $id, 'state' => $state, 'finance_scope_id' => $stage['finance_scope_id'] ?? null,
                'transaction_id' => $stage['transaction_id'] ?? null, 'expires_at' => $stage['expires_at'] ?? null];
        }
        foreach ($objects as $object) {
            $base = basename($object);
            $id = str_ends_with($base, '.bin') ? substr($base, 0, -4) : $base;
            if (! isset($seen[$id])) {
                $results[] = ['id' => $id, 'state' => 'manifest_missing'];
                $seen[$id] = true;
            }
        }
        // A database reference must also be reported when both files are missing.
        foreach (DB::table('receipt_objects')->select('id', 'finance_scope_id', 'transaction_id', 'expires_at')->cursor() as $object) {
            if (! isset($seen[$object->id])) {
                $results[] = ['id' => $object->id, 'state' => 'manifest_missing', 'finance_scope_id' => (int) $object->finance_scope_id,
                    'transaction_id' => (int) $object->transaction_id, 'expires_at' => $object->expires_at];
            }
        }

        return $results;
    }
}
