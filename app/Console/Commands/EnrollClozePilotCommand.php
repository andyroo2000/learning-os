<?php

namespace App\Console\Commands;

use App\Domain\Study\ClozePilot\EnrollClozePilot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class EnrollClozePilotCommand extends Command
{
    protected $signature = 'study:cloze-pilot {userId} {definition : Path to a reviewed JSON definition}';

    protected $description = 'Enroll fresh test cards in the online-only rotating cloze pilot';

    public function handle(EnrollClozePilot $enroll): int
    {
        $user = Validator::make(['id' => $this->argument('userId')], ['id' => ['required', 'integer', 'min:1']])->validate();
        $path = $this->argument('definition');
        if (! is_file($path) || filesize($path) > 262144) {
            $this->error('Provide a JSON file no larger than 256 KiB.');

            return self::FAILURE;
        }
        $data = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        $target = $enroll->handle((int) $user['id'], $data);
        $this->info('Pilot target: '.$target->id);

        return self::SUCCESS;
    }
}
