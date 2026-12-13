<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientProject;

/**
 * Links projects to the clients directory, keeps directory rows and open
 * sibling projects in sync, and captures frozen client snapshots on completion.
 */
class ClientProjectContactService
{
    /**
     * @param  array<string, mixed>  $data  Validated project payload (mutated in place).
     */
    public function applyForCreate(array &$data, bool $syncDirectory = true): void
    {
        $clientId = isset($data['client_id']) && $data['client_id'] !== '' && $data['client_id'] !== null
            ? (int) $data['client_id']
            : null;

        if ($clientId === null) {
            $clientId = $this->resolveOrCreateClientFromProjectContact($data);
        } elseif ($syncDirectory) {
            $client = $this->syncDirectoryFromProjectContact($clientId, $data);
            if ($client !== null) {
                $this->syncOpenProjectsFromClient($client);
            }
        }

        $data['client_id'] = $clientId;
    }

    /**
     * @param  array<string, mixed>  $data  Validated project payload (mutated in place).
     */
    public function applyForUpdate(ClientProject $project, array &$data, bool $syncDirectory = true): void
    {
        if ($project->isCompleted()) {
            $this->stripClientFieldsFromData($data);

            return;
        }

        // Absent client_id means this payload is not a directory edit.
        // Do not fall back to the project's current id (that would sync or
        // recreate a clients row from denormalised project contact).
        if (! array_key_exists('client_id', $data)) {
            return;
        }

        $clientId = $data['client_id'] !== '' && $data['client_id'] !== null
            ? (int) $data['client_id']
            : null;

        if ($clientId === null) {
            $merged = $this->mergeProjectContact($project, $data);
            $clientId = $this->resolveOrCreateClientFromProjectContact($merged);
        } elseif ($syncDirectory) {
            $client = $this->syncDirectoryFromProjectContact($clientId, $this->mergeProjectContact($project, $data));
            if ($client !== null) {
                $this->syncOpenProjectsFromClient($client, (int) $project->id);
            }
        }

        $data['client_id'] = $clientId;
    }

    /** Ensure quotation shortcuts and legacy rows gain a directory link. */
    public function ensureProjectLinkedToDirectory(ClientProject $project): void
    {
        $this->linkProjectToClientDirectory($project);
    }

    /**
     * Link a project to the clients directory using stored project contact fields.
     *
     * @return 'already_linked'|'linked_existing'|'created'|'skipped_no_name'
     */
    public function linkProjectToClientDirectory(ClientProject $project, bool $dryRun = false): string
    {
        if ($this->projectHasValidClientLink($project)) {
            return 'already_linked';
        }

        $contact = $this->contactDataFromProjectRow($project);
        $name = trim((string) ($contact['client_name'] ?? ''));
        if ($name === '') {
            return 'skipped_no_name';
        }

        $existing = $this->findMatchingClient(
            $name,
            $contact['client_email'] ?? null,
            $contact['client_phone'] ?? null
        );

        if ($existing) {
            if (! $dryRun) {
                $project->forceFill(['client_id' => $existing->id])->saveQuietly();
                if (! in_array($project->status, ClientProject::statusesHiddenFromOngoingList(), true)) {
                    $this->backfillBlankOpenProjectFieldsFromClient($project, $existing);
                }
            }

            return 'linked_existing';
        }

        if ($dryRun) {
            return 'created';
        }

        $clientId = $this->createClientFromProjectContact($contact);
        if ($clientId) {
            $project->forceFill(['client_id' => $clientId])->saveQuietly();
        }

        return $clientId ? 'created' : 'skipped_no_name';
    }

    /**
     * Propagate directory contact/billing fields onto all open projects linked
     * to the client, leaving completed and closed projects untouched and
     * preserving existing project-specific service addresses.
     */
    public function syncOpenProjectsFromClient(Client $client, ?int $excludeProjectId = null): int
    {
        $projects = ClientProject::query()
            ->where('client_id', $client->id)
            ->whereNotIn('status', ClientProject::statusesHiddenFromOngoingList())
            ->when($excludeProjectId !== null && $excludeProjectId > 0, fn ($q) => $q->whereKeyNot($excludeProjectId))
            ->get();

        $updated = 0;

        foreach ($projects as $project) {
            if ($project->isCompleted() || $project->isClosed()) {
                continue;
            }

            $primaryEmail = filled($client->email) ? trim((string) $client->email) : null;
            $secondaryEmail = filled($client->email_secondary) ? trim((string) $client->email_secondary) : null;
            if ($primaryEmail !== null && $secondaryEmail !== null && strcasecmp($primaryEmail, $secondaryEmail) === 0) {
                $secondaryEmail = null;
            }

            $updates = [
                'client_contact_name' => filled($client->contact_name) ? trim((string) $client->contact_name) : null,
                'client_email' => $primaryEmail,
                'client_email_secondary' => $secondaryEmail,
                'client_billing_email' => filled($client->billing_email) ? trim((string) $client->billing_email) : null,
                'client_phone' => filled($client->phone) ? $client->phone : null,
            ];

            if (trim((string) $client->name) !== '') {
                $updates['client_name'] = $client->name;
            }

            $updates = array_merge($updates, $this->backfillAddressUpdatesFromClient($project->getAttributes(), $client));

            $project->fill($updates);
            if ($project->isDirty()) {
                $project->saveQuietly();
                $updated++;
            }
        }

        return $updated;
    }

    public function projectHasValidClientLink(ClientProject $project): bool
    {
        if (! $project->client_id) {
            return false;
        }

        return Client::query()->whereKey($project->client_id)->exists();
    }

    /**
     * Raw project-row contact fields (ignores completion snapshot accessors).
     *
     * @return array<string, mixed>
     */
    public function contactDataFromProjectRow(ClientProject $project): array
    {
        $attrs = $project->getAttributes();
        $data = [];
        foreach (ClientProject::clientContactFieldKeys() as $key) {
            $data[$key] = $attrs[$key] ?? null;
        }

        return $data;
    }

    public function findMatchingClient(?string $name, ?string $email, ?string $phone): ?Client
    {
        $emailNorm = $this->normalizeEmail($email);
        if ($emailNorm !== '') {
            $match = Client::query()
                ->whereRaw('LOWER(TRIM(email)) = ?', [$emailNorm])
                ->orderBy('id')
                ->first();
            if ($match) {
                return $match;
            }
        }

        $nameNorm = strtolower(trim((string) $name));
        $phoneNorm = $this->normalizePhoneDigits($phone);
        if ($nameNorm !== '' && $phoneNorm !== '') {
            return Client::query()
                ->whereRaw('LOWER(TRIM(name)) = ?', [$nameNorm])
                ->where('phone', $phoneNorm)
                ->orderBy('id')
                ->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function resolveOrCreateClientFromProjectContact(array &$data): ?int
    {
        $name = trim((string) ($data['client_name'] ?? ''));
        if ($name === '') {
            return null;
        }

        $existing = $this->findMatchingClient(
            $name,
            $data['client_email'] ?? null,
            $data['client_phone'] ?? null
        );

        if ($existing) {
            $this->hydrateBlankContactDataFromClient($data, $existing);

            return $existing->id;
        }

        return $this->createClientFromProjectContact($data);
    }

    /**
     * Fill only blank contact/billing fields on a new project payload from a
     * matched directory client, preserving any values already provided.
     *
     * @param  array<string, mixed>  $data
     */
    protected function hydrateBlankContactDataFromClient(array &$data, Client $client): void
    {
        foreach ($this->missingContactFieldsFromClient($data, $client) as $key => $value) {
            $data[$key] = $value;
        }
    }

    /**
     * Backfill only blank contact/billing fields on an existing open project
     * after linking it to a directory client.
     */
    protected function backfillBlankOpenProjectFieldsFromClient(ClientProject $project, Client $client): bool
    {
        if ($project->isCompleted() || $project->isClosed()) {
            return false;
        }

        $updates = $this->missingContactFieldsFromClient($project->getAttributes(), $client);
        if ($updates === []) {
            return false;
        }

        $project->forceFill($updates)->saveQuietly();

        return true;
    }

    /**
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    protected function missingContactFieldsFromClient(array $current, Client $client): array
    {
        $isBlank = static fn (mixed $v): bool => trim((string) ($v ?? '')) === '';
        $updates = [];

        if ($isBlank($current['client_name'] ?? null) && ! $isBlank($client->name)) {
            $updates['client_name'] = $client->name;
        }
        if ($isBlank($current['client_contact_name'] ?? null) && ! $isBlank($client->contact_name)) {
            $updates['client_contact_name'] = trim((string) $client->contact_name);
        }
        if ($isBlank($current['client_email'] ?? null) && ! $isBlank($client->email)) {
            $updates['client_email'] = trim((string) $client->email);
        }

        $effectivePrimary = trim((string) ($updates['client_email'] ?? ($current['client_email'] ?? '')));
        if ($isBlank($current['client_email_secondary'] ?? null) && ! $isBlank($client->email_secondary)) {
            $secondary = trim((string) $client->email_secondary);
            if ($effectivePrimary === '' || strcasecmp($effectivePrimary, $secondary) !== 0) {
                $updates['client_email_secondary'] = $secondary;
            }
        }

        if ($isBlank($current['client_billing_email'] ?? null) && ! $isBlank($client->billing_email)) {
            $updates['client_billing_email'] = trim((string) $client->billing_email);
        }
        if ($isBlank($current['client_phone'] ?? null) && ! $isBlank($client->phone)) {
            $updates['client_phone'] = $client->phone;
        }

        return array_merge($updates, $this->backfillAddressUpdatesFromClient($current, $client));
    }

    /**
     * Copy the directory address (or missing coordinates for a matching address)
     * without ever overwriting an existing project-specific service address.
     *
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    protected function backfillAddressUpdatesFromClient(array $current, Client $client): array
    {
        $rawAddress = trim((string) ($current['client_address'] ?? ''));
        $clientAddress = trim((string) ($client->address ?? ''));

        if ($rawAddress === '' && $clientAddress !== '') {
            return [
                'client_address' => $client->address,
                'client_address_place_id' => $client->address_place_id,
                'client_address_latitude' => $client->address_latitude,
                'client_address_longitude' => $client->address_longitude,
            ];
        }

        if (
            $rawAddress !== ''
            && $clientAddress !== ''
            && strcasecmp($rawAddress, $clientAddress) === 0
            && (! filled($current['client_address_latitude'] ?? null) || ! filled($current['client_address_longitude'] ?? null))
            && $client->address_latitude !== null
            && $client->address_longitude !== null
        ) {
            return [
                'client_address_place_id' => ($current['client_address_place_id'] ?? null) ?: $client->address_place_id,
                'client_address_latitude' => $client->address_latitude,
                'client_address_longitude' => $client->address_longitude,
            ];
        }

        return [];
    }

    protected function normalizeEmail(?string $email): string
    {
        return strtolower(trim((string) $email));
    }

    protected function normalizePhoneDigits(?string $phone): string
    {
        return preg_replace('/\D/', '', (string) $phone);
    }

    public function captureClientSnapshot(ClientProject $project): void
    {
        if ($project->client_snapshot_captured_at !== null) {
            return;
        }

        $attrs = $project->getAttributes();
        $snapshot = [];
        foreach (ClientProject::clientSnapshotKeys() as $key) {
            $snapshot[$key] = $attrs[$key] ?? null;
        }

        $project->forceFill([
            'client_snapshot' => $snapshot,
            'client_snapshot_captured_at' => now(),
        ])->saveQuietly();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function createClientFromProjectContact(array $data): ?int
    {
        $name = trim((string) ($data['client_name'] ?? ''));
        if ($name === '') {
            return null;
        }

        $client = Client::create([
            'name' => $name,
            'contact_name' => filled($data['client_contact_name'] ?? null) ? $data['client_contact_name'] : null,
            'email' => filled($data['client_email'] ?? null) ? $data['client_email'] : null,
            'email_secondary' => filled($data['client_email_secondary'] ?? null) ? $data['client_email_secondary'] : null,
            'billing_email' => filled($data['client_billing_email'] ?? null) ? $data['client_billing_email'] : null,
            'phone' => filled($data['client_phone'] ?? null) ? $data['client_phone'] : null,
            'address' => filled($data['client_address'] ?? null) ? $data['client_address'] : null,
            'address_place_id' => filled($data['client_address_place_id'] ?? null) ? $data['client_address_place_id'] : null,
            'address_latitude' => $data['client_address_latitude'] ?? null,
            'address_longitude' => $data['client_address_longitude'] ?? null,
        ]);

        return $client->id;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function syncDirectoryFromProjectContact(int $clientId, array $data): ?Client
    {
        $client = Client::query()->find($clientId);
        if (! $client) {
            return null;
        }

        $name = trim((string) ($data['client_name'] ?? ''));
        if ($name === '') {
            return null;
        }

        $address = filled($data['client_address'] ?? null) ? $data['client_address'] : null;
        $placeId = filled($data['client_address_place_id'] ?? null) ? $data['client_address_place_id'] : null;
        $lat = $data['client_address_latitude'] ?? null;
        $lng = $data['client_address_longitude'] ?? null;

        if ($address === null) {
            $placeId = null;
            $lat = null;
            $lng = null;
        } elseif ($lat === null || $lng === null) {
            $placeId = $placeId ?: $client->address_place_id;
            $lat = $lat ?? $client->address_latitude;
            $lng = $lng ?? $client->address_longitude;
        }

        $client->update([
            'name' => $name,
            'contact_name' => filled($data['client_contact_name'] ?? null) ? $data['client_contact_name'] : null,
            'email' => filled($data['client_email'] ?? null) ? $data['client_email'] : null,
            'email_secondary' => filled($data['client_email_secondary'] ?? null) ? $data['client_email_secondary'] : null,
            'billing_email' => filled($data['client_billing_email'] ?? null) ? $data['client_billing_email'] : null,
            'phone' => filled($data['client_phone'] ?? null) ? $data['client_phone'] : null,
            'address' => $address,
            'address_place_id' => $placeId,
            'address_latitude' => $lat,
            'address_longitude' => $lng,
        ]);

        return $client->fresh();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mergeProjectContact(ClientProject $project, array $data): array
    {
        $merged = [];
        foreach (ClientProject::clientContactFieldKeys() as $key) {
            $merged[$key] = array_key_exists($key, $data)
                ? $data[$key]
                : $project->getRawOriginal($key);
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function stripClientFieldsFromData(array &$data): void
    {
        foreach (array_merge(
            ['client_id'],
            ClientProject::clientContactFieldKeys()
        ) as $key) {
            unset($data[$key]);
        }
    }
}
