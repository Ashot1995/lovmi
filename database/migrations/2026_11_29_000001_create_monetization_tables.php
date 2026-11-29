<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Monetisation schema. Purely additive: no existing table, column or row is changed or removed.
 * All amounts are integers in Telegram Stars (XTR).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Runtime feature switches (no deploy needed). Modes are validated in App\Monetization\Features.
        Schema::create('feature_flags', function (Blueprint $table) {
            $table->string('key', 60)->primary();
            $table->string('mode', 20);
            $table->foreignId('updated_by_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('kind', 20);
            // Likes / super likes in a pack, boost minutes, or subscription days.
            $table->unsignedInteger('quantity');
            $table->boolean('is_active')->default(false);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_kind_check CHECK (kind IN ('subscription','boost','super_likes','extra_likes'))");
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_quantity_check CHECK (quantity > 0)');

        // Versioned prices: a change inserts a row; orders keep the price they were created with.
        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('stars');
            $table->foreignId('created_by_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->index(['product_id', 'id']);
        });
        DB::statement('ALTER TABLE product_prices ADD CONSTRAINT product_prices_stars_check CHECK (stars BETWEEN 1 AND 100000)');

        Schema::create('payment_orders', function (Blueprint $table) {
            $table->id();
            // Opaque id used in the signed invoice payload.
            $table->string('public_id', 24)->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->char('identity_hash', 64)->nullable()->index();
            $table->bigInteger('telegram_user_id')->nullable();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('price_id')->constrained('product_prices')->restrictOnDelete();
            $table->string('kind', 20);
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('stars');
            $table->string('status', 12)->default('created');
            $table->timestamp('expires_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at']);
        });
        DB::statement("ALTER TABLE payment_orders ADD CONSTRAINT payment_orders_status_check CHECK (status IN ('created','paid','expired','cancelled','refunded'))");

        // Inbox of Telegram payment events, written before any processing so nothing is lost.
        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            // Unique per Telegram charge (successful_payment) or per refund event.
            $table->string('event_key', 200)->unique();
            $table->bigInteger('telegram_user_id');
            $table->string('invoice_payload', 128)->nullable();
            $table->string('currency', 8);
            $table->unsignedInteger('total_amount');
            $table->string('telegram_payment_charge_id', 200)->nullable();
            $table->boolean('is_recurring')->default(false);
            $table->boolean('is_first_recurring')->default(false);
            $table->timestamp('subscription_expiration_date')->nullable();
            $table->string('status', 12)->default('received');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('error', 200)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE payment_events ADD CONSTRAINT payment_events_status_check CHECK (status IN ('received','processed','unmatched','failed'))");
        DB::statement("ALTER TABLE payment_events ADD CONSTRAINT payment_events_type_check CHECK (type IN ('payment','refund'))");

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 24)->unique();
            $table->foreignId('order_id')->nullable()->constrained('payment_orders')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->char('identity_hash', 64)->nullable()->index();
            $table->bigInteger('telegram_user_id')->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->unsignedInteger('quantity');
            $table->string('currency', 8);
            $table->unsignedInteger('stars');
            // Each Telegram charge can be recorded exactly once.
            $table->string('telegram_payment_charge_id', 200)->unique();
            $table->boolean('is_recurring')->default(false);
            $table->boolean('is_first_recurring')->default(false);
            $table->string('status', 12)->default('paid');
            $table->unsignedInteger('refunded_stars')->default(0);
            $table->timestamp('refunded_at')->nullable();
            $table->timestamp('paid_at');
            $table->timestamps();
            $table->index(['paid_at']);
            $table->index(['user_id', 'paid_at']);
        });
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_status_check CHECK (status IN ('paid','refunded'))");
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_currency_check CHECK (currency = 'XTR')");
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_refund_check CHECK (refunded_stars <= stars)');

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('stars');
            $table->string('source', 12);
            $table->string('reason', 500)->nullable();
            $table->foreignId('admin_user_id')->nullable()->constrained()->nullOnDelete();
            // What could not be taken back because it was already used (e.g. spent likes).
            $table->jsonb('adjustments')->default('{}');
            $table->timestamp('created_at');
        });
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_source_check CHECK (source IN ('admin','telegram'))");

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->char('identity_hash', 64)->index();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 14);
            $table->string('status', 12)->default('active');
            // First charge of a Stars subscription: identifies it for editUserStarSubscription.
            $table->string('telegram_payment_charge_id', 200)->nullable()->unique();
            $table->boolean('auto_renew')->default(false);
            $table->timestamp('started_at');
            $table->timestamp('current_period_end');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('granted_by_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->index(['identity_hash', 'current_period_end']);
            $table->index(['status', 'current_period_end']);
        });
        DB::statement("ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_source_check CHECK (source IN ('stars','complimentary'))");
        DB::statement("ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_status_check CHECK (status IN ('active','cancelled','expired','refunded','revoked'))");

        // Purchased / granted balances, keyed by identity so deleting the account cannot duplicate them.
        Schema::create('balances', function (Blueprint $table) {
            $table->id();
            $table->char('identity_hash', 64);
            $table->string('kind', 20);
            $table->unsignedInteger('amount')->default(0);
            $table->timestamps();
            $table->unique(['identity_hash', 'kind']);
        });
        DB::statement("ALTER TABLE balances ADD CONSTRAINT balances_kind_check CHECK (kind IN ('extra_likes','super_likes','boost_credits'))");
        DB::statement('ALTER TABLE balances ADD CONSTRAINT balances_amount_check CHECK (amount >= 0)');

        Schema::create('balance_ledger', function (Blueprint $table) {
            $table->id();
            $table->char('identity_hash', 64);
            $table->string('kind', 20);
            $table->integer('delta');
            $table->unsignedInteger('balance_after');
            $table->string('reason', 20);
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            // Makes grants idempotent (e.g. one monthly boost credit per subscription period).
            $table->string('idempotency_key', 120)->nullable()->unique();
            $table->timestamp('created_at');
            $table->index(['identity_hash', 'kind', 'id']);
        });

        Schema::create('boosts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 12);
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('minutes');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedInteger('impressions')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'ends_at']);
            $table->index(['ends_at']);
        });
        DB::statement("ALTER TABLE boosts ADD CONSTRAINT boosts_source_check CHECK (source IN ('purchase','credit','admin'))");

        Schema::create('ad_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('advertiser', 120)->nullable();
            $table->string('status', 16)->default('draft');
            $table->string('kind', 8);
            $table->text('text');
            $table->string('image_path', 255)->nullable();
            $table->text('image_file_id')->nullable();
            $table->string('button_label', 40)->nullable();
            $table->string('url', 500)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->char('country_code', 2)->nullable();
            $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('max_impressions')->nullable();
            $table->unsignedSmallInteger('max_per_user_per_day')->default(1);
            $table->unsignedInteger('impressions_count')->default(0);
            $table->unsignedInteger('clicks_count')->default(0);
            $table->foreignId('created_by_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->foreignId('reviewed_by_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'starts_at', 'ends_at']);
        });
        DB::statement("ALTER TABLE ad_campaigns ADD CONSTRAINT ad_campaigns_status_check CHECK (status IN ('draft','pending','approved','rejected','paused','ended'))");
        DB::statement("ALTER TABLE ad_campaigns ADD CONSTRAINT ad_campaigns_kind_check CHECK (kind IN ('text','image'))");

        // Impressions keep the member id only for frequency capping; advertisers see aggregates only.
        Schema::create('ad_impressions', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 16)->unique();
            $table->foreignId('campaign_id')->constrained('ad_campaigns')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->date('day');
            $table->timestamp('clicked_at')->nullable();
            $table->timestamp('created_at');
            $table->index(['campaign_id', 'user_id', 'day']);
            $table->index(['created_at']);
        });

        // Financial audit trail (no personal data beyond ids).
        Schema::create('financial_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('action', 60);
            $table->foreignId('admin_user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->jsonb('metadata')->default('{}');
            $table->timestamp('created_at');
            $table->index(['subject_type', 'subject_id']);
            $table->index(['created_at']);
        });
    }

    public function down(): void
    {
        foreach (['financial_audit_logs', 'ad_impressions', 'ad_campaigns', 'boosts', 'balance_ledger', 'balances', 'subscriptions',
            'refunds', 'payments', 'payment_events', 'payment_orders', 'product_prices', 'products', 'feature_flags'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
