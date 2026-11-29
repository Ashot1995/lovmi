<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\DiscoveryService;
use App\Services\IdentityHasher;
use App\Services\LikeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LoadTest extends Command
{
    protected $signature = 'lovmi:loadtest {--members=50000 : Synthetic members to generate} {--queries=300 : Discovery queries to time} {--likes=300 : Likes to time}';

    protected $description = 'Repeatable load test on synthetic data. Only runs against a database whose name ends with "_load".';

    public function handle(DiscoveryService $discovery, LikeService $likes, IdentityHasher $hasher): int
    {
        $database = (string) DB::connection()->getDatabaseName();
        if (! app()->environment(['local', 'testing']) || ! str_ends_with($database, '_load')) {
            $this->error("Refusing to run: environment must be local and the database name must end with \"_load\" (current: {$database}).");

            return self::FAILURE;
        }

        $members = (int) $this->option('members');
        $this->call('migrate:fresh', ['--force' => true]);

        $this->info("Generating {$members} synthetic members with SQL…");
        $started = microtime(true);
        // No Telegram ids: synthetic rows can never be messaged. Spread over ~55 km around Yerevan.
        DB::statement("
            INSERT INTO users (public_id, identity_hash, locale, status, referral_code, last_active_at, registered_at, created_at, updated_at)
            SELECT 'load' || lpad(g::text, 8, '0'), md5(g::text) || md5((g + 1)::text), 'en', 'active', 'L' || lpad(g::text, 9, '0'),
                   now() - (random() * interval '20 days'), now() - interval '40 days', now() - interval '40 days', now()
            FROM generate_series(1, {$members}) g");
        DB::statement("
            INSERT INTO profiles (user_id, display_name, birth_date, gender, bio, country_code, city_id, city_key, latitude, longitude,
                                  location_source, photos_count, is_complete, published_at, moderation_status, impressions_count, created_at, updated_at)
            SELECT u.id, 'Load' || u.id, (current_date - interval '18 years' - interval '60 days' - (random() * 365 * 25)::int * interval '1 day')::date,
                   (ARRAY['man','woman','woman','man','non_binary'])[1 + (u.id % 5)], CASE WHEN u.id % 3 = 0 THEN NULL ELSE 'Synthetic load-test profile.' END,
                   'AM', c.id, 'id:' || c.id, round((40.18 + (random() - 0.5))::numeric, 2), round((44.51 + (random() - 0.5) * 1.3)::numeric, 2),
                   'manual', 1 + (u.id % 4), true, now() - (random() * interval '40 days'), 'approved', (random() * 400)::int, now(), now()
            FROM users u CROSS JOIN (SELECT id FROM cities WHERE name_en = 'Yerevan') c");
        DB::statement("
            INSERT INTO profile_photos (profile_id, telegram_file_id, telegram_file_unique_id, position, width, height, created_at, updated_at)
            SELECT p.id, 'load-file-' || p.id, 'load-' || p.id, 0, 800, 1000, now(), now() FROM profiles p");
        DB::statement("
            INSERT INTO user_preferences (user_id, interested_in, min_age, max_age, max_distance_km, show_distance, created_at, updated_at)
            SELECT u.id, (ARRAY['men','women','everyone'])[1 + (u.id % 3)], 18, 18 + 12 + (u.id % 30), (ARRAY[25,50,100,NULL])[1 + (u.id % 4)], true, now(), now()
            FROM users u");
        DB::statement('INSERT INTO notification_preferences (user_id, created_at, updated_at) SELECT id, now(), now() FROM users');
        DB::statement('ANALYZE');
        $this->line(sprintf('  generated in %.1fs', microtime(true) - $started));

        $viewers = User::query()->with(['profile', 'preferences'])->inRandomOrder()->limit((int) $this->option('queries'))->get();

        $timings = [];
        $empty = 0;
        foreach ($viewers as $viewer) {
            $t = microtime(true);
            $empty += $discovery->next($viewer) === null ? 1 : 0;
            $timings[] = (microtime(true) - $t) * 1000;
        }
        $this->report('discovery->next()', $timings);
        $this->line("  empty results: {$empty}/".count($timings));

        $timings = [];
        $created = 0;
        foreach ($viewers->take((int) $this->option('likes')) as $viewer) {
            $candidate = $discovery->next($viewer);
            if ($candidate === null) {
                continue;
            }
            $t = microtime(true);
            $created += $likes->like($viewer, $candidate['profile']->user)->created() ? 1 : 0;
            $timings[] = (microtime(true) - $t) * 1000;
        }
        $this->report('like()', $timings);
        $this->line("  likes created: {$created}");

        // One heavy user: how discovery behaves after many likes and skips.
        $heavy = $viewers->first();
        $t = microtime(true);
        for ($i = 0; $i < 200 && ($next = $discovery->next($heavy)); $i++) {
            $discovery->skip($heavy, $next['profile']->user);
        }
        $this->line(sprintf('200 consecutive browse+skip for one member: %.0f ms total', (microtime(true) - $t) * 1000));

        return self::SUCCESS;
    }

    private function report(string $label, array $ms): void
    {
        if ($ms === []) {
            $this->line("{$label}: no samples");

            return;
        }
        sort($ms);
        $pick = fn (float $p) => $ms[(int) min(count($ms) - 1, floor($p * count($ms)))];
        $this->line(sprintf('%s over %d calls: avg %.1f ms, p50 %.1f, p95 %.1f, p99 %.1f, max %.1f',
            $label, count($ms), array_sum($ms) / count($ms), $pick(0.5), $pick(0.95), $pick(0.99), end($ms)));
    }
}
