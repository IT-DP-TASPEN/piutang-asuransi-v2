<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppJobRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Review D5: a burst of reminders waits out the 5/min limiter instead of burning tries=3 on rate-limit releases.
     */
    public function test_a_burst_beyond_the_rate_limit_is_released_not_failed(): void
    {
        Carbon::setTestNow('2026-06-01 08:00:00');
        config([
            'queue.default' => 'database',
            'services.whatsapp.endpoint' => 'http://wa.test',
            'services.whatsapp.enabled' => true,
            'services.whatsapp.rate_limit_per_minute' => 5,
        ]);
        Http::fake(['http://wa.test/*' => Http::response(['ok' => true])]);
        Http::preventStrayRequests();

        foreach (range(1, 20) as $i) {
            SendWhatsAppMessageJob::dispatch("62811000000{$i}", "Pesan {$i}")->onQueue('whatsapp');
        }

        // Ten minutes of a worker running every few seconds.
        foreach (range(0, 10 * 12) as $tick) {
            Carbon::setTestNow(Carbon::parse('2026-06-01 08:00:00')->addSeconds($tick * 5));
            Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'whatsapp', '--stop-when-empty' => true, '--sleep' => 0]);
        }

        $this->assertSame(0, DB::table('failed_jobs')->count(), 'Rate-limit releases exhausted the job attempts.');
        $this->assertSame(0, DB::table('jobs')->count());
        Http::assertSentCount(20);
    }
}
