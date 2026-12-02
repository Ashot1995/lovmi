<?php

namespace Tests\Feature\Tmp;

use App\Jobs\SendNotification;
use App\Models\Notification;
use App\Models\ProfilePhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** TEMPORARY (not committed): renders what the bot sends as a Telegram-like chat for visual checks. */
class UiTranscriptTest extends TestCase
{
    use RefreshDatabase;

    private array $log = [];

    private int $seen = 0;

    private ?int $chat = null;

    private function note(string $text): void
    {
        $this->flush();
        $this->log[] = ['user', $text];
    }

    private function flush(): void
    {
        $recorded = Http::recorded()->all();
        foreach (array_slice($recorded, $this->seen) as [$request]) {
            $method = basename(parse_url($request->url(), PHP_URL_PATH));
            $data = $request->isMultipart()
                ? collect($request->data())->mapWithKeys(fn ($p) => [$p['name'] => $p['name'] === 'photo' ? '__AVATAR__' : $p['contents']])->all()
                : $request->data();
            foreach (['reply_markup', 'media'] as $k) {
                if (isset($data[$k]) && is_string($data[$k])) {
                    $data[$k] = json_decode($data[$k], true);
                }
            }
            if ($this->chat === null || (int) ($data['chat_id'] ?? 0) === $this->chat) {
                $this->log[] = ['bot', $method, $data];
            }
        }
        $this->seen = count($recorded);
    }

    private function render(string $title): string
    {
        $this->flush();
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES);
        $fmt = fn ($s) => nl2br(strip_tags((string) $s, '<b><i><u><a><code>'));
        $kb = function ($m) use ($e) {
            if (isset($m['keyboard'])) {
                $h = '<div class="rk">';
                foreach ($m['keyboard'] as $row) {
                    $h .= '<div class="row">';
                    foreach ($row as $b) {
                        $h .= '<span class="btn r">'.$e($b['text']).'</span>';
                    }
                    $h .= '</div>';
                }

                return $h.'<div class="sys">↑ reply keyboard (persistent='.(! empty($m['is_persistent']) ? 'yes' : 'no').')</div></div>';
            }
            if (empty($m['inline_keyboard'])) {
                return '';
            }
            $h = '<div class="kb">';
            foreach ($m['inline_keyboard'] as $row) {
                $h .= '<div class="row">';
                foreach ($row as $b) {
                    $h .= '<span class="btn">'.$e($b['text']).'</span>';
                }
                $h .= '</div>';
            }

            return $h.'</div>';
        };
        $photo = fn ($id) => $id === '__AVATAR__' ? '<img class="ph" src="avatar.png">'
            : '<div class="ph fake" style="background:hsl('.(crc32((string) $id) % 360).',45%,68%)">📷 '.$e($id).'</div>';
        $out = [];
        foreach ($this->log as $x) {
            if ($x[0] === 'user') {
                $out[] = '<div class="u"><span>'.$e($x[1]).'</span></div>';

                continue;
            }
            [, $m, $d] = $x;
            $out[] = match ($m) {
                'sendMessage' => '<div class="b">'.$fmt($d['text'] ?? '').$kb($d['reply_markup'] ?? null).'</div>',
                'sendPhoto' => '<div class="b">'.$photo($d['photo'] ?? '').'<div class="cap">'.$fmt($d['caption'] ?? '').'</div>'.$kb($d['reply_markup'] ?? null).'</div>',
                'sendMediaGroup' => '<div class="b"><div class="alb n'.count($d['media']).'">'.implode('', array_map(fn ($i) => $photo($i['media']), $d['media'])).'</div><div class="sys">album · tap to open full screen and swipe</div></div>',
                'editMessageText' => '<div class="sys">✏️ edited:</div><div class="b edited">'.$fmt($d['text'] ?? '').$kb($d['reply_markup'] ?? null).'</div>',
                default => '',
            };
        }
        $this->log = [];

        return '<section><h2>'.$e($title).'</h2>'.implode("\n", $out).'</section>';
    }

    private function photos(User $u, int $n): void
    {
        $u->profile->photos()->delete();
        for ($i = 0; $i < $n; $i++) {
            ProfilePhoto::query()->create(['profile_id' => $u->profile->id, 'telegram_file_id' => $u->profile->display_name.'-'.($i + 1), 'telegram_file_unique_id' => "u{$u->id}-{$i}", 'position' => $i]);
        }
        $u->profile->update(['photos_count' => $n]);
    }

    public function test_render(): void
    {
        $sections = [];
        foreach (['en', 'ru', 'hy'] as $n => $lang) {
            $this->fakeTelegram();
            $this->seen = Http::recorded()->count();
            $viewer = User::factory()->member(['gender' => 'man', 'display_name' => 'Aram'], ['interested_in' => 'women'])->create(['telegram_id' => 7600000 + $n, 'locale' => $lang]);
            $mariam = User::factory()->member(['gender' => 'woman', 'display_name' => 'Mariam', 'bio' => 'Coffee, mountains and good books.'], ['interested_in' => 'men'])->create(['locale' => $lang]);
            $this->photos($mariam, 3);
            $ani = User::factory()->member(['gender' => 'woman', 'display_name' => 'Ani', 'bio' => 'Jazz and long walks.'], ['interested_in' => 'men'])->create(['locale' => $lang]);
            $this->photos($ani, 1);
            config(['lovmi.discovery.weights.jitter' => 0]);
            $this->chat = $viewer->telegram_id;

            $this->note('taps 🔍 Search');
            $this->sendText($viewer, '/search');
            $this->travel(3)->seconds();
            $this->note('taps 💌');
            $this->sendText($viewer, '💌');
            $this->note('writes: "Hi! Message me @aram_hy"');
            $this->sendText($viewer, 'Hi! Message me @aram_hy');
            $this->note('writes: "Hi! Your mountain photo is great — which trail was it?"');
            $this->sendText($viewer, 'Hi! Your mountain photo is great — which trail was it?');
            $this->travel(3)->seconds();
            $this->note('taps 💤');
            $this->sendText($viewer, '💤');
            $sections[] = $this->render("[$lang] Browsing: album card, 💌, next card, 💤");

            // the recipient of the 💌
            $first = \App\Models\Like::query()->where('liker_id', $viewer->id)->first();
            $to = User::query()->find($first->liked_id);
            $this->chat = $to->telegram_id;
            $this->seen = Http::recorded()->count();
            Notification::query()->where('user_id', $to->id)->where('status', 'pending')->get()->each(fn ($x) => SendNotification::dispatchSync($x->id));
            $sections[] = $this->render("[$lang] What ".$to->profile->display_name.' receives');

            // legacy member with 5 photos opens the photo manager
            $old = User::factory()->member(['display_name' => 'Narek'], [], 1)->create(['telegram_id' => 7610000 + $n, 'locale' => $lang]);
            $this->photos($old, 5);
            $this->chat = $old->telegram_id;
            $this->seen = Http::recorded()->count();
            $this->note('opens 📷 Photos (has 5 from before)');
            $this->tap($old, 'p:photos');
            $sections[] = $this->render("[$lang] Photo manager with photos kept from before");
        }

        $css = 'body{font-family:-apple-system,Segoe UI,sans-serif;background:#8fa9c4;margin:0;padding:16px}section{max-width:430px;margin:0 auto 28px;background:#c9d8e6;border-radius:12px;padding:12px}h2{font-size:13px;margin:0 0 8px;color:#123}
.b{background:#fff;border-radius:12px;padding:8px 10px;margin:6px 40px 6px 0;font-size:14px;line-height:1.35}.edited{outline:2px dashed #e7a}.u{text-align:right;margin:6px 0}.u span{display:inline-block;background:#e1ffc7;border-radius:12px;padding:6px 10px;font-size:13px}
.kb{margin-top:6px}.row{display:flex;gap:4px;margin-top:4px}.btn{flex:1;text-align:center;background:#e9eef3;border-radius:8px;padding:7px 4px;font-size:12.5px;color:#245}.r{background:#f7f7f7;font-size:20px;padding:10px 4px}.rk{background:#dfe5ea;border-radius:10px;padding:6px;margin-top:8px}
.ph{width:100%;border-radius:8px;display:block}.fake{height:150px;display:flex;align-items:center;justify-content:center;color:#fff;font-size:16px}.alb{display:grid;gap:3px}.alb.n2{grid-template-columns:1fr 1fr}.alb.n3{grid-template-columns:1fr 1fr}.alb.n3 .ph:first-child{grid-column:1/3;height:200px}
.cap{margin-top:6px}.sys{font-size:11.5px;color:#456;margin:6px 0 2px;text-align:center}';
        $dir = getenv('UI_OUT');
        @mkdir($dir, 0777, true);
        copy(resource_path('images/default-avatar.png'), $dir.'/avatar.png');
        file_put_contents($dir.'/index.html', '<!doctype html><meta charset="utf-8"><title>Lovmi browsing UI</title><style>'.$css.'</style>'.implode("\n", $sections));
        $this->assertTrue(true);
    }
}
