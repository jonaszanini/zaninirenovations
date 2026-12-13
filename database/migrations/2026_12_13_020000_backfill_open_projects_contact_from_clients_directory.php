<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill blank contact and billing fields on existing open projects from
 * their linked Clients directory entry. Completed, cancelled, and rejected
 * projects stay untouched, and existing project service addresses are preserved.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (
            ! Schema::hasTable('clients')
            || ! Schema::hasTable('client_projects')
            || ! Schema::hasColumns('client_projects', ['client_id', 'client_contact_name', 'client_billing_email'])
            || ! Schema::hasColumns('clients', ['id', 'name', 'contact_name', 'email', 'email_secondary', 'billing_email', 'phone', 'address'])
        ) {
            return;
        }

        $isBlank = static fn (mixed $v): bool => trim((string) ($v ?? '')) === '';

        DB::table('client_projects')
            ->whereNotNull('client_id')
            ->whereNotIn('status', ['completed', 'cancelled', 'rejected'])
            ->orderBy('id')
            ->chunkById(100, function ($projects) use ($isBlank): void {
                $clientIds = $projects
                    ->pluck('client_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->filter(static fn (int $id): bool => $id > 0)
                    ->unique()
                    ->values()
                    ->all();

                if ($clientIds === []) {
                    return;
                }

                $clients = DB::table('clients')
                    ->whereIn('id', $clientIds)
                    ->get()
                    ->keyBy('id');

                foreach ($projects as $project) {
                    $client = $clients->get((int) $project->client_id);
                    if (! $client) {
                        continue;
                    }

                    $updates = [];

                    if ($isBlank($project->client_name) && ! $isBlank($client->name)) {
                        $updates['client_name'] = trim((string) $client->name);
                    }
                    if ($isBlank($project->client_contact_name) && ! $isBlank($client->contact_name)) {
                        $updates['client_contact_name'] = trim((string) $client->contact_name);
                    }
                    if ($isBlank($project->client_email) && ! $isBlank($client->email)) {
                        $updates['client_email'] = trim((string) $client->email);
                    }

                    $effectivePrimary = trim((string) ($updates['client_email'] ?? ($project->client_email ?? '')));
                    if ($isBlank($project->client_email_secondary) && ! $isBlank($client->email_secondary)) {
                        $secondary = trim((string) $client->email_secondary);
                        if ($effectivePrimary === '' || strcasecmp($effectivePrimary, $secondary) !== 0) {
                            $updates['client_email_secondary'] = $secondary;
                        }
                    }

                    if ($isBlank($project->client_billing_email) && ! $isBlank($client->billing_email)) {
                        $updates['client_billing_email'] = trim((string) $client->billing_email);
                    }

                    if ($isBlank($project->client_phone)) {
                        $digits = preg_replace('/\D/', '', (string) ($client->phone ?? '')) ?? '';
                        if ($digits !== '') {
                            $updates['client_phone'] = $digits;
                        }
                    }

                    if ($isBlank($project->client_address) && ! $isBlank($client->address)) {
                        $updates['client_address'] = $client->address;
                        $updates['client_address_place_id'] = $client->address_place_id;
                        $updates['client_address_latitude'] = $client->address_latitude;
                        $updates['client_address_longitude'] = $client->address_longitude;
                    } elseif (
                        ! $isBlank($project->client_address)
                        && ! $isBlank($client->address)
                        && strcasecmp(trim((string) $project->client_address), trim((string) $client->address)) === 0
                        && ($project->client_address_latitude === null || $project->client_address_longitude === null)
                        && $client->address_latitude !== null
                        && $client->address_longitude !== null
                    ) {
                        $updates['client_address_place_id'] = $project->client_address_place_id ?: $client->address_place_id;
                        $updates['client_address_latitude'] = $client->address_latitude;
                        $updates['client_address_longitude'] = $client->address_longitude;
                    }

                    if ($updates !== []) {
                        DB::table('client_projects')
                            ->where('id', $project->id)
                            ->update($updates);
                    }
                }
            }, 'id');
    }

    public function down(): void
    {
        // Backfilled contact fields from linked client records are kept on rollback.
    }
};
