<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Media\Actions\CreateMediaAssetAction;
use App\Domain\Media\Data\CreateMediaAssetData;
use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\Actions\DiscardGeneratedStudyMediaAction;
use App\Domain\Study\Actions\PersistGeneratedStudyMediaAction;
use App\Domain\Study\Exceptions\StudyPreviewMediaGenerationException;
use App\Domain\Study\Services\FishAudioSpeechGenerator;
use App\Domain\Study\Support\StudyMediaGenerationRateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class ClozeVoiceRecording
{
    public function __construct(
        private readonly FishAudioSpeechGenerator $speech,
        private readonly StudyMediaGenerationRateLimiter $limiter,
        private readonly CreateMediaAssetAction $create,
        private readonly DiscardGeneratedStudyMediaAction $discard,
    ) {}

    /** The job's per-variant overlap lock covers recovery, synthesis and attachment. */
    public function prepare(string $variantId, array $input): MediaAsset
    {
        $key = $this->key($variantId);
        $receipt = Cache::get($key);
        if ($receipt !== null && $receipt['input'] !== $this->fingerprint($input)) {
            $this->discardObsolete($this->metadata($receipt));
            Cache::forget($key);
            $receipt = null;
        }

        $data = $receipt === null ? null : $this->recover($receipt, $key);
        $data ??= $this->generate($input, $key);

        // CreateMediaAssetAction accepts an identical retry of the same owner, ID and metadata.
        return $this->create->handle($data)->mediaAsset;
    }

    public function finish(string $variantId, MediaAsset $asset, bool $attached): void
    {
        if (! $attached) {
            $this->discard->handleIfUnreferenced($asset);
        }
        Cache::forget($this->key($variantId));
    }

    public function pendingMediaId(string $variantId): ?string
    {
        return Cache::get($this->key($variantId))['id'] ?? null;
    }

    public function abandon(string $variantId, ?string $expectedId = null): void
    {
        $key = $this->key($variantId);
        $receipt = Cache::get($key);
        if ($receipt === null) {
            return;
        }
        if ($expectedId !== null && $receipt['id'] !== $expectedId) {
            return;
        }
        $this->discardObsolete($this->metadata($receipt));
        Cache::forget($key);
    }

    private function key(string $variantId): string
    {
        return 'cloze-voice:recording:'.strtolower($variantId);
    }

    private function fingerprint(array $input): string
    {
        return hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    }

    private function synthesize(array $input): string
    {
        $this->limiter->consume($input['owner'], background: true);
        $bytes = $this->speech->generate($input['text'], $input['voice']);
        $size = strlen($bytes);
        if ($size < 1 || $size > PersistGeneratedStudyMediaAction::MAX_GENERATED_BYTES) {
            throw StudyPreviewMediaGenerationException::invalidProviderOutput('Fish Audio');
        }

        return $bytes;
    }

    private function generate(array $input, string $key): CreateMediaAssetData
    {
        // The overlap guard excludes simultaneous writers. Refuse to pay if stale cleanup failed.
        if (Cache::has($key)) {
            throw StudyPreviewMediaGenerationException::storageFailed();
        }
        $bytes = $this->synthesize($input);
        // Store only the identity and integrity data before writing. Outlive the one-day retry window.
        $receipt = [
            'input' => $this->fingerprint($input), 'owner' => $input['owner'], 'id' => strtolower((string) Str::ulid()),
            'size' => strlen($bytes), 'checksum' => hash('sha256', $bytes),
        ];
        $data = $this->metadata($receipt);
        if (! Cache::add($key, $receipt, now()->addDays(2))) {
            throw StudyPreviewMediaGenerationException::storageFailed();
        }
        if (! Storage::disk($data->disk)->put($data->path, $bytes)) {
            throw StudyPreviewMediaGenerationException::storageFailed();
        }

        return $data;
    }

    private function metadata(array $receipt): CreateMediaAssetData
    {
        $filename = $receipt['id'].'.mp3';

        return CreateMediaAssetData::fromInput(
            userId: $receipt['owner'],
            disk: MediaAsset::DISK_MEDIA,
            path: "study/generated/{$receipt['owner']}/{$filename}",
            mimeType: 'audio/mpeg',
            sizeBytes: $receipt['size'],
            checksumSha256: $receipt['checksum'],
            originalFilename: $filename,
            id: $receipt['id'],
        );
    }

    private function recover(array $receipt, string $key): ?CreateMediaAssetData
    {
        $data = $this->metadata($receipt);
        $disk = Storage::disk($data->disk);
        if (! $disk->exists($data->path) && ! MediaAsset::query()->whereKey($data->id)->exists()) {
            // A failed write left neither a file nor an asset to recover.
            Cache::forget($key);

            return null;
        }
        $bytes = $disk->get($data->path);
        if ($bytes === null) {
            throw StudyPreviewMediaGenerationException::storageFailed(
                new \RuntimeException('Cannot read stored audio for cloze variant media '.$data->id),
            );
        }
        if (strlen($bytes) !== $data->sizeBytes || hash('sha256', $bytes) !== $data->checksumSha256) {
            throw StudyPreviewMediaGenerationException::storageFailed();
        }

        return $data;
    }

    private function discardObsolete(CreateMediaAssetData $data): void
    {
        $asset = MediaAsset::query()->where('disk', $data->disk)->where('path', $data->path)->first();
        if ($asset === null && ! Storage::disk($data->disk)->delete($data->path)) {
            throw StudyPreviewMediaGenerationException::storageFailed();
        }
        if ($asset?->id === $data->id && $asset->user_id === $data->userId) {
            $this->discard->handleIfUnreferenced($asset);
        }
    }
}
