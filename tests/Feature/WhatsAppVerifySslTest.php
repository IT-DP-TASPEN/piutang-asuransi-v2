<?php

namespace Tests\Feature;

use App\Services\Notification\WhatsAppNotificationService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppVerifySslTest extends TestCase
{
    public function test_verify_ssl_config_controls_tls_verification(): void
    {
        $verify = [];
        Http::fake(function ($request, $options) use (&$verify) {
            $verify[] = $options['verify'] ?? null;

            return Http::response(['ok' => true]);
        });
        config(['services.whatsapp.endpoint' => 'https://wa.test', 'services.whatsapp.enabled' => true]);

        config(['services.whatsapp.verify_ssl' => false]);
        $this->assertTrue(app(WhatsAppNotificationService::class)->send('628123', 'hi'));

        config(['services.whatsapp.verify_ssl' => true]);
        $this->assertTrue(app(WhatsAppNotificationService::class)->send('628123', 'hi'));

        $this->assertSame([false, true], $verify);
    }

    public function test_token_type_config_controls_authorization_scheme(): void
    {
        $auth = [];
        Http::fake(function ($request) use (&$auth) {
            $auth[] = $request->header('Authorization')[0] ?? null;

            return Http::response(['ok' => true]);
        });
        config(['services.whatsapp.endpoint' => 'https://wa.test', 'services.whatsapp.enabled' => true, 'services.whatsapp.token' => 'x']);

        config(['services.whatsapp' => Arr::except(config('services.whatsapp'), 'token_type')]);
        $this->assertTrue(app(WhatsAppNotificationService::class)->send('628123', 'hi'));

        config(['services.whatsapp.token_type' => 'Basic']);
        $this->assertTrue(app(WhatsAppNotificationService::class)->send('628123', 'hi'));

        $this->assertSame(['Bearer x', 'Basic x'], $auth);
    }
}
