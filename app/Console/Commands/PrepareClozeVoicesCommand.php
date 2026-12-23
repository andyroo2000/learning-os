<?php

namespace App\Console\Commands;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Support\NewCardQueuePosition;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozeVoiceVariant;
use App\Domain\Study\ClozePilot\PrepareClozeVoices;
use App\Domain\Study\Support\StudyCardGenerationDefaults;
use App\Support\Identifiers\CanonicalUlid;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;

final class PrepareClozeVoicesCommand extends Command
{
    protected $signature = 'study:prepare-cloze-voices {userId}
        {--manifest= : Reviewed JSON array of id, target and original ULIDs from a file or php://stdin}
        {--apply : Schedule paid generation after verifying every original}
        {--retry-missing : Also request unfinished recordings from earlier runs}';

    protected $description = 'Preview or prepare alternate speakers for audited original Sato cloze recordings';

    public function handle(PrepareClozeVoices $voices, NewCardQueuePosition $queue): int
    {
        try {
            $user = Validator::make(['id' => $this->argument('userId')], [
                'id' => ['required', 'integer', 'min:1', 'exists:users,id'],
            ])->validate();
            $userId = (int) $user['id'];
            $rows = $this->manifest((string) $this->option('manifest'));
            $summary = DB::transaction(function () use ($queue, $userId, $rows, $voices): string {
                $queue->lockOwner($userId);
                $contexts = $this->verify($userId, $rows);

                return $this->prepare($voices, $contexts, $rows);
            });
        } catch (InvalidArgumentException|JsonException|ValidationException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->info($summary);

        return self::SUCCESS;
    }

    private function localFile(string $path): bool
    {
        return ! str_contains($path, '://') && is_file($path) && is_readable($path);
    }

    private function readManifest(string $path): string
    {
        if ($path !== 'php://stdin' && ! $this->localFile($path)) {
            throw new InvalidArgumentException('Provide a local --manifest file or php://stdin.');
        }
        $json = file_get_contents($path, false, null, 0, 262145);
        if ($json === false || strlen($json) > 262144) {
            throw new InvalidArgumentException('Provide a readable manifest no larger than 256 KiB.');
        }

        return $json;
    }

    /** @return list<array{id:string,target:string,original:string}> */
    private function manifest(string $path): array
    {
        $rows = json_decode($this->readManifest($path), false, 8, JSON_THROW_ON_ERROR);
        if (! is_array($rows) || $rows === []) {
            throw new InvalidArgumentException('The manifest must be a nonempty JSON array.');
        }
        $input = [];
        foreach ($rows as $row) {
            $values = Validator::make(['row' => (array) $row], [
                'row' => ['array:id,target,original'],
                'row.id' => ['required', 'string', 'ulid'],
                'row.target' => ['required', 'string', 'ulid'],
                'row.original' => ['required', 'string', 'ulid'],
            ])->validate();
            $input[] = array_map(CanonicalUlid::normalize(...), $values['row']);
        }
        if (count(array_unique(array_column($input, 'id'))) !== count($rows)) {
            throw new InvalidArgumentException('A context may appear only once in the manifest.');
        }

        return $input;
    }

    /** @return list<ClozePilotContext> */
    private function verify(int $userId, array $rows): array
    {
        $contexts = ClozePilotContext::query()->join('cloze_pilot_targets as t', 't.id', 'cloze_pilot_contexts.target_id')
            ->where('t.user_id', $userId)->whereIn('cloze_pilot_contexts.id', array_column($rows, 'id'))
            ->where('editor_version', 3)->where('revision', 1)->where('evidence_version', 1)
            ->whereNull('draft')->whereNull('removed_at')->whereNull('disabled_at')
            ->get(['cloze_pilot_contexts.*'])->keyBy('id');
        $attached = $this->attachedOriginals($userId, $rows);
        $approved = [];
        foreach ($rows as $index => $row) {
            $context = $contexts->get($row['id']);
            if (! $this->matches($context, $row) || ! $attached->get($row['target'])?->containsStrict('original', $row['original'])) {
                throw new InvalidArgumentException('Manifest row '.($index + 1).' no longer matches an eligible original. No jobs scheduled.');
            }
            $approved[] = $context;
        }

        return $approved;
    }

    private function attachedOriginals(int $userId, array $rows): Collection
    {
        return Card::query()->ownedByActiveDeck($userId)
            ->join('cloze_pilot_targets as t', 't.production_card_id', 'cards.id')
            ->whereColumn('cards.cloze_pilot_target_id', 't.id')
            ->join('card_media', 'card_media.card_id', 'cards.id')
            ->join('media_assets as m', 'm.id', 'card_media.media_asset_id')
            ->where('m.user_id', $userId)->whereIn('m.id', array_column($rows, 'original'))
            ->select(['t.id as target', 'm.id as original'])->toBase()->get()->groupBy('target');
    }

    private function matches(?ClozePilotContext $context, array $row): bool
    {
        return $context?->target_id === $row['target']
            && ClozeVoiceVariant::baseAudioId($context) === $row['original']
            && ($context->published_content['voice_id'] ?? null) === StudyCardGenerationDefaults::VOICE_ID
            && ($context->published_content['random_voice'] ?? true) === true;
    }

    private function summary(array $rows, bool $retry): string
    {
        $bases = array_column($rows, 'original', 'id');
        $speakers = array_diff(StudyCardGenerationDefaults::VOICE_IDS, [StudyCardGenerationDefaults::VOICE_ID]);
        $existing = ClozeVoiceVariant::query()->whereIn('context_id', array_keys($bases))
            ->whereIn('voice_id', $speakers)->get()
            ->filter(static fn ($variant): bool => $variant->base_audio_id === $bases[$variant->context_id]);
        $ready = $existing->whereNotNull('media_asset_id')->count();
        $pending = $existing->count() - $ready;
        $count = count($rows);
        $missing = $count * count($speakers) - $existing->count();
        $planned = $missing + ($retry ? $pending : 0);

        return "$count contexts, $ready ready, $pending pending, $missing missing, $planned planned";
    }

    private function prepare(PrepareClozeVoices $voices, array $contexts, array $rows): string
    {
        $retry = (bool) $this->option('retry-missing');
        $summary = $this->summary($rows, $retry);
        if (! $this->option('apply')) {
            return "Dry run. $summary. No jobs scheduled.";
        }
        $count = count($contexts);
        $requested = 0;
        foreach ($contexts as $index => $context) {
            $requested += $voices->schedule($context, $index, $count, $retry);
        }

        return "Applied. $summary. Requested $requested jobs.";
    }
}
