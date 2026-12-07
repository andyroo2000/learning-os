<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozeConversion\ApplyClozeConversion;
use App\Domain\Study\ClozeConversion\ClozeConversionAccess;
use App\Domain\Study\ClozeConversion\ClozeConversionPlan;
use App\Domain\Study\ClozeConversion\PreviewClozeConversion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\Support\ClozePilotRace;
use Tests\TestCase;

class ClozeConversionConcurrencyPostgresTest extends TestCase
{
    use ClozePilotFixture;

    public function test_concurrent_previews_and_applications_share_one_conversion(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL is required for row-lock concurrency.');
        }
        ['user' => $user, 'target' => $target, 'definition' => $definition] = $this->pilot();
        try {
            $target->delete();
            $input = $this->input($definition);
            $id = strtolower((string) Str::ulid());
            $previews = ClozePilotRace::run(fn () => app(ClozeConversionAccess::class)->locked(
                $user->id, $id, fn ($lockedId) => app(PreviewClozeConversion::class)->handle($user->id, $lockedId, $input)->id,
            ));
            $this->assertSame([$id, $id], $previews);
            $applied = ClozePilotRace::run(fn () => app(ClozeConversionAccess::class)->locked(
                $user->id, $id, fn ($lockedId) => app(ApplyClozeConversion::class)->handle(ClozeConversionPlan::findOrFail($lockedId))->id,
            ));
            $this->assertSame([$input['targetId'], $input['targetId']], $applied);
            $this->assertSame(1, DB::table('cloze_conversion_plans')->where('user_id', $user->id)->count());
            $this->assertSame(3, DB::table('cloze_pilot_contexts')->where('target_id', $input['targetId'])->count());
        } finally {
            DB::table('users')->where('id', $user->id)->delete();
        }
    }

    private function input(array $definition): array
    {
        return ['targetId' => strtolower((string) Str::ulid()), 'productionCardId' => $definition['production_card_id'],
            'recognitionCardIds' => $definition['recognition_card_ids'], 'retireProductionCardIds' => [],
            'label' => '延期する', 'reading' => 'えんきする', 'sense' => 'postpone', 'timeZone' => 'America/New_York', 'roles' => [],
            'contexts' => array_map(fn (array $context): array => [
                'id' => $context['id'], 'content' => ['sentence' => $context['audio_text'],
                    'blank_start' => mb_strpos($context['audio_text'], '延期'), 'blank_length' => 6,
                    'reading' => $context['reading'], 'translation' => $context['translation'],
                    'audio_asset_id' => $context['audio_asset_id'], 'audio_text' => $context['audio_text']],
            ], $definition['contexts'])];
    }
}
