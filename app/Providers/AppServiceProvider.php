<?php

namespace App\Providers;

use App\BusinessLogic\SmsParser;
use App\Domains\Brand\Models\Brand;
use App\Domains\Brand\Services\BrandMatcher;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;
use App\BusinessLogic\SmsTemplateDetector;
use App\BusinessLogic\SmsTransactionProcessor;
use App\Contracts\SmsParser as SmsParserContract;
use App\Contracts\SmsTemplateDetector as SmsTemplateDetectorContract;
use App\Contracts\SmsTransactionProcessor as SmsTransactionProcessorContract;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->bind(SmsParserContract::class, SmsParser::class);
        $this->app->bind(SmsTemplateDetectorContract::class, SmsTemplateDetector::class);
        $this->app->bind(SmsTransactionProcessorContract::class, SmsTransactionProcessor::class);

        // One per request or queue job, so a sync of many messages reads the brands once
        $this->app->scoped(BrandMatcher::class);
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // A brand added, renamed, given new aliases or deleted is matched from the next SMS on
        Brand::saved(fn () => $this->app->make(BrandMatcher::class)->forget());
        Brand::deleted(fn () => $this->app->make(BrandMatcher::class)->forget());

        // A brand made inside a rolled-back savepoint (a sync message that lost a race) no longer exists
        Event::listen(TransactionRolledBack::class, fn () => $this->app->make(BrandMatcher::class)->forget());

        // Outside production, a write naming a column that isn't fillable fails loudly instead of being dropped
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
    }
}
