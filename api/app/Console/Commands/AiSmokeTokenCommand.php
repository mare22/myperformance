<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\WritesSecretFile;
use App\Domain\Ai\RunTokens;
use App\Domain\Photos\PhotoFiles;
use App\Domain\Photos\PhotoImages;
use App\Domain\Training\Payloads\Context;
use App\Models\AiJob;
use App\Models\AiRunToken;
use App\Models\Enums\AiJobKind;
use App\Models\Enums\AiJobStatus;
use App\Models\Meal;
use App\Models\Scopes\UserScope;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * A run token for the AI worker's smoke test (`./mp ai-smoke --mcp laravel`):
 * a `running` chat job of a THROWAWAY account (e2e-...@example.com, never a real user)
 * and its MCP run token, minted by RunTokens like a real run's. The token goes to a file (mode
 * 600, never overwritten, never printed), with the job id and the user id beside it:
 *
 *   php artisan mp:ai-smoke-token e2e-ai-smoke-1@example.com --token-file=/e2e/token.json
 *   -> /e2e/token.json: {"run_id": 12, "user_id": 34, "token": "mpr_...", "mcp_url": "http://mp-nginx/mcp"}
 *
 * The token expires after 15 minutes like any other; deleting the throwaway (mp:e2e-user delete)
 * removes the job and the token with it.
 *
 * --meal-photos: instead, a processing run of a waiting meal with two photos (the committed synthetic
 * pictures in tests/Fixtures/photos: a 1200x1600 "label" and a small "dish"), its meal_parse job and
 * a meal_parse token bound to that meal; the file also lists each photo's id, kind and the short
 * hash and size of exactly what meal_to_cost will hand the model (./mp ai-smoke photo --mcp laravel
 * checks those arrived at the model API).
 */
class AiSmokeTokenCommand extends Command
{
    use WritesSecretFile;

    protected $signature = 'mp:ai-smoke-token
        {email : The throwaway account (e2e-...@example.com)}
        {--token-file= : Where the JSON with the token is written (mode 600, never overwritten)}
        {--meal-photos : A meal_parse token for a new waiting meal with two synthetic photos}';

    protected $description = 'Mint an MCP run token for a throwaway account, for the AI worker\'s smoke test';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (! E2eUserCommand::isThrowaway($email)) {
            $this->error('Only a throwaway account (e2e-...@example.com) gets a smoke token.');

            return self::FAILURE;
        }
        $file = (string) $this->option('token-file');
        if ($file === '') {
            $this->error('--token-file is required: the token is written there, never printed.');

            return self::FAILURE;
        }
        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            $this->error('No such throwaway account; make it with mp:e2e-user create first.');

            return self::FAILURE;
        }
        try {
            $this->assertSecretFileWritable($file);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $photos = [];
        if ($this->option('meal-photos')) {
            [$job, $meal, $photos] = UserScope::actingAs($user, fn () => $this->mealWithPhotos($user));
            $token = RunTokens::mint($job, AiRunToken::SCOPE_MEAL_PARSE, $meal);
        } else {
            $job = UserScope::actingAs($user, fn () => AiJob::query()->create([
                'kind' => AiJobKind::Chat,
                'status' => AiJobStatus::Running,
                'started_at' => now(),
                'input' => ['smoke' => true],
            ]));
            $token = RunTokens::mint($job, AiRunToken::SCOPE_CHAT);
        }

        $this->writeSecretFile($file, (string) json_encode([
            'run_id' => (int) $job->getKey(),
            'user_id' => (int) $user->getKey(),
            'token' => $token,
            'mcp_url' => 'http://mp-nginx/mcp',
        ] + ($photos === [] ? [] : ['photos' => $photos])));
        $this->info("Smoke token for job {$job->getKey()} written to {$file}.");

        return self::SUCCESS;
    }

    /**
     * A waiting meal of today with the two synthetic photos, and a running meal_parse job for it.
     *
     * @return array{0: AiJob, 1: Meal, 2: list<array<string, mixed>>}
     */
    private function mealWithPhotos(User $user): array
    {
        $ctx = Context::for($user);
        $meal = Meal::query()->create(['local_date' => $ctx->today, 'time' => '20:00', 'slot' => 'dinner', 'sentence' => 'pola ovoga', 'status' => 'pending', 'source' => 'app']);
        $photos = [];
        foreach (['label-1200x1600.jpg' => 'food_label', 'meal-64x48.jpg' => 'meal'] as $n => $kind) {
            $bytes = (string) file_get_contents(base_path('tests/Fixtures/photos/'.$n));
            $size = (array) getimagesizefromstring($bytes);
            $path = PhotoFiles::mint('image/jpeg', $ctx->today);
            PhotoFiles::write((int) $user->getKey(), $path, $bytes);
            $photo = $meal->photos()->create(['kind' => $kind, 'path' => $path, 'mime' => 'image/jpeg', 'bytes' => strlen($bytes),
                'width' => (int) $size[0], 'height' => (int) $size[1], 'sha256' => hash('sha256', $bytes), 'position' => count($photos), 'taken_on' => $ctx->today]);
            $sent = PhotoImages::variant($photo, PhotoImages::MODEL);
            $sentBytes = (string) file_get_contents($sent['path']);
            $photos[] = ['id' => (int) $photo->getKey(), 'kind' => $kind, 'sha12' => substr(hash('sha256', $sentBytes), 0, 12),
                'bytes' => strlen($sentBytes), 'width' => $sent['width'], 'height' => $sent['height']];
        }
        $job = AiJob::query()->create([
            'kind' => AiJobKind::MealParse,
            'status' => AiJobStatus::Running,
            'started_at' => now(),
            'input' => ['smoke' => true],
        ]);
        $job->subject()->associate($meal);
        $job->save();

        return [$job, $meal, $photos];
    }
}
