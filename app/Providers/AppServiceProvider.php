<?php

namespace App\Providers;

use App\Contracts\InsuranceCoverLetterPdfRenderer;
use App\Models\ApiIntegrationLog;
use App\Models\BranchOffice;
use App\Models\CkpnAgeBucket;
use App\Models\CkpnCalculationRule;
use App\Models\CkpnParameterChange;
use App\Models\ClaimDocumentRequirement;
use App\Models\ClaimDocumentType;
use App\Models\ClaimStatus;
use App\Models\InsuranceCompany;
use App\Models\InsuranceCoverLetter;
use App\Models\InsuranceCoverLetterSetting;
use App\Models\InsuranceReceivable;
use App\Models\InsuranceReceivableDocument;
use App\Models\ReceivablePayment;
use App\Models\ReceivablePaymentRequest;
use App\Observers\InsuranceReceivableObserver;
use App\Policies\ApiIntegrationLogPolicy;
use App\Policies\BranchOfficePolicy;
use App\Policies\CkpnAgeBucketPolicy;
use App\Policies\CkpnCalculationRulePolicy;
use App\Policies\CkpnParameterChangePolicy;
use App\Policies\ClaimDocumentRequirementPolicy;
use App\Policies\ClaimDocumentTypePolicy;
use App\Policies\ClaimStatusPolicy;
use App\Policies\InsuranceCompanyPolicy;
use App\Policies\InsuranceCoverLetterPolicy;
use App\Policies\InsuranceCoverLetterSettingPolicy;
use App\Policies\InsuranceReceivableDocumentPolicy;
use App\Policies\InsuranceReceivablePolicy;
use App\Policies\ReceivablePaymentPolicy;
use App\Policies\ReceivablePaymentRequestPolicy;
use App\Policies\RolePolicy;
use App\RateLimit\WhatsAppRateLimit;
use App\Services\InsuranceCoverLetter\DompdfInsuranceCoverLetterPdfRenderer;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Drawer\Utils;
use Spatie\Permission\Models\Role;
use STS\FilamentImpersonate\Events\EnterImpersonation;
use STS\FilamentImpersonate\Events\LeaveImpersonation;
use Throwable;

use function Livewire\on;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(InsuranceCoverLetterPdfRenderer::class, DompdfInsuranceCoverLetterPdfRenderer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The impersonation package swaps the user without a new session id; rotate it like a login would.
        Event::listen([EnterImpersonation::class, LeaveImpersonation::class], fn () => session()->migrate(true));

        // A file over PHP's upload_max_filesize never reaches Livewire and the upload hangs; refuse it in the browser instead.
        // FilePond reads the KB limit as 1000 bytes, so divide by 1000 to match PHP's byte limit.
        FileUpload::configureUsing(fn (FileUpload $upload) => $upload->maxSize((int) floor(UploadedFile::getMaxFilesize() / 1000)));

        Gate::policy(BranchOffice::class, BranchOfficePolicy::class);
        Gate::policy(InsuranceCompany::class, InsuranceCompanyPolicy::class);
        Gate::policy(ClaimDocumentType::class, ClaimDocumentTypePolicy::class);
        Gate::policy(ClaimDocumentRequirement::class, ClaimDocumentRequirementPolicy::class);
        Gate::policy(InsuranceCoverLetterSetting::class, InsuranceCoverLetterSettingPolicy::class);
        Gate::policy(ClaimStatus::class, ClaimStatusPolicy::class);
        Gate::policy(CkpnAgeBucket::class, CkpnAgeBucketPolicy::class);
        Gate::policy(CkpnCalculationRule::class, CkpnCalculationRulePolicy::class);
        Gate::policy(CkpnParameterChange::class, CkpnParameterChangePolicy::class);
        Gate::policy(InsuranceReceivable::class, InsuranceReceivablePolicy::class);
        Gate::policy(InsuranceReceivableDocument::class, InsuranceReceivableDocumentPolicy::class);
        Gate::policy(ReceivablePayment::class, ReceivablePaymentPolicy::class);
        Gate::policy(ReceivablePaymentRequest::class, ReceivablePaymentRequestPolicy::class);
        Gate::policy(InsuranceCoverLetter::class, InsuranceCoverLetterPolicy::class);
        Gate::policy(ApiIntegrationLog::class, ApiIntegrationLogPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);

        WhatsAppRateLimit::onAppBoot();

        InsuranceReceivable::observe(InsuranceReceivableObserver::class);

        // Livewire only shows validation errors keyed to a component property. Domain actions throw errors keyed to
        // business rules ('installment_repayment', 'approval', ...), which no form field renders: the user saw a
        // modal that did nothing. Surface those as a notification; field errors still render inline.
        on('exception', function (object $target, Throwable $e): void {
            // Livewire also passes Form objects as the target; their errors render through the owning component.
            if (! $e instanceof ValidationException || ! $target instanceof Component) {
                return;
            }

            $messages = collect($e->errors())
                ->reject(fn (array $messages, string $key): bool => Utils::hasProperty($target, Str::before($key, '.')))
                ->flatten()
                ->unique()
                ->values();

            if ($messages->isNotEmpty()) {
                Notification::make()->danger()->title($messages->first())->body($messages->slice(1)->implode("\n") ?: null)->send();
            }
        });
    }
}
