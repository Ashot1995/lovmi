<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive changes to existing tables. Every new column is nullable or has a default, so existing
 * rows stay valid and no data is rewritten. The free like counter (daily_like_usage.used, quota ≤ 20)
 * is left exactly as it was: Premium and purchased likes are counted in separate columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_like_usage', function (Blueprint $table) {
            $table->unsignedInteger('premium_used')->default(0);
            $table->unsignedInteger('extra_used')->default(0);
            $table->unsignedSmallInteger('super_used')->default(0);
            $table->unsignedSmallInteger('undo_used')->default(0);
            $table->unsignedInteger('profiles_viewed')->default(0);
        });

        Schema::table('likes', function (Blueprint $table) {
            $table->boolean('is_super')->default(false);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('last_skipped_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_skipped_at')->nullable();
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->unsignedSmallInteger('height_cm')->nullable();
            $table->string('intention', 16)->nullable();
            $table->jsonb('languages')->default('[]');
            $table->jsonb('interests')->default('[]');
        });
        DB::statement('ALTER TABLE profiles ADD CONSTRAINT profiles_height_check CHECK (height_cm IS NULL OR height_cm BETWEEN 120 AND 230)');
        DB::statement("ALTER TABLE profiles ADD CONSTRAINT profiles_intention_check CHECK (intention IS NULL OR intention IN ('serious','casual','friendship','open'))");
        DB::statement('CREATE INDEX profiles_languages_gin ON profiles USING gin (languages)');
        DB::statement('CREATE INDEX profiles_interests_gin ON profiles USING gin (interests)');

        Schema::table('user_preferences', function (Blueprint $table) {
            $table->foreignId('filter_city_id')->nullable()->constrained('cities')->nullOnDelete();
            $table->unsignedSmallInteger('filter_active_days')->nullable();
            $table->jsonb('filter_intentions')->default('[]');
            $table->jsonb('filter_languages')->default('[]');
            $table->jsonb('filter_interests')->default('[]');
            $table->unsignedSmallInteger('filter_min_height')->nullable();
            $table->unsignedSmallInteger('filter_max_height')->nullable();
            $table->boolean('filter_has_bio')->default(false);
            $table->unsignedSmallInteger('filter_min_photos')->nullable();
        });
        DB::statement('ALTER TABLE user_preferences ADD CONSTRAINT user_preferences_filters_check CHECK (
            (filter_active_days IS NULL OR filter_active_days BETWEEN 1 AND 90)
            AND (filter_min_height IS NULL OR filter_min_height BETWEEN 120 AND 230)
            AND (filter_max_height IS NULL OR filter_max_height BETWEEN 120 AND 230)
            AND (filter_min_photos IS NULL OR filter_min_photos BETWEEN 1 AND 6))');

        // Purchase terms acceptance is recorded like the other legal documents.
        DB::statement('ALTER TABLE legal_consents DROP CONSTRAINT legal_consents_document_check');
        DB::statement("ALTER TABLE legal_consents ADD CONSTRAINT legal_consents_document_check CHECK (document IN ('terms','privacy','age_18','purchase_terms'))");

        $this->seedPermissions();
        $this->seedCatalogue();
        $this->seedFlags();
    }

    private function seedPermissions(): void
    {
        $permissions = [
            'monetization.view' => 'View revenue and monetisation statistics',
            'monetization.manage' => 'Change prices, products, allowances and feature switches',
            'subscriptions.manage' => 'Grant, extend and revoke complimentary Premium',
            'payments.view' => 'View payments and orders',
            'payments.refund' => 'Refund payments',
            'ads.manage' => 'Create and edit advertising campaigns',
            'ads.review' => 'Approve or reject advertisements',
        ];
        foreach ($permissions as $name => $label) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'label' => $label]);
        }
        $ids = DB::table('permissions')->pluck('id', 'name');
        $grants = [
            'super_admin' => array_keys($permissions),
            'moderator' => ['ads.review'],
            'analyst' => ['monetization.view'],
        ];
        foreach ($grants as $role => $names) {
            $roleId = DB::table('roles')->where('name', $role)->value('id');
            foreach ($names as $name) {
                DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $ids[$name]]);
            }
        }
    }

    /** Products start inactive; prices are the initial proposal and are editable in the admin panel. */
    private function seedCatalogue(): void
    {
        $products = [
            // code, kind, quantity, initial Stars price, sort
            // 100 Stars: one 100-Star pack ($1.99 on the US App Store, the most expensive channel, on 2026-11-29)
            // keeps a first-time buyer under the USD 3 target. See docs/MONETIZATION.md.
            ['premium_monthly', 'subscription', 30, 100, 1],
            ['boost_30m', 'boost', 30, 25, 10],
            ['boost_24h', 'boost', 1440, 75, 11],
            ['super_likes_1', 'super_likes', 1, 10, 20],
            ['super_likes_5', 'super_likes', 5, 40, 21],
            ['extra_likes_10', 'extra_likes', 10, 15, 30],
            ['extra_likes_20', 'extra_likes', 20, 25, 31],
            ['extra_likes_50', 'extra_likes', 50, 50, 32],
        ];
        foreach ($products as [$code, $kind, $quantity, $stars, $sort]) {
            if (DB::table('products')->where('code', $code)->exists()) {
                continue;
            }
            $id = DB::table('products')->insertGetId([
                'code' => $code, 'kind' => $kind, 'quantity' => $quantity, 'is_active' => false, 'sort' => $sort,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('product_prices')->insert(['product_id' => $id, 'stars' => $stars, 'created_at' => now()]);
        }
    }

    /**
     * Safe defaults: nothing can be bought (payments off), and existing free behaviour is unchanged
     * ("who liked me" stays free for everyone until Premium is activated).
     */
    private function seedFlags(): void
    {
        $flags = [
            'payments' => 'disabled',
            'emergency_stop' => 'disabled',
            'premium' => 'disabled',
            'who_liked_me' => 'everyone',
            'undo_skip' => 'premium',
            'priority_visibility' => 'premium',
            'boost' => 'purchase',
            'super_like' => 'premium_purchase',
            'extra_likes' => 'purchase',
            'ads' => 'enabled',
            'filter_city' => 'everyone',
            'filter_recently_active' => 'premium',
            'filter_intention' => 'premium',
            'filter_languages' => 'premium',
            'filter_interests' => 'premium',
            'filter_height' => 'premium',
            'filter_has_bio' => 'everyone',
            'filter_min_photos' => 'premium',
        ];
        foreach ($flags as $key => $mode) {
            DB::table('feature_flags')->insertOrIgnore(['key' => $key, 'mode' => $mode, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('feature_flags')->delete();
        DB::statement('ALTER TABLE legal_consents DROP CONSTRAINT legal_consents_document_check');
        DB::statement("ALTER TABLE legal_consents ADD CONSTRAINT legal_consents_document_check CHECK (document IN ('terms','privacy','age_18'))");
        Schema::table('user_preferences', function (Blueprint $table) {
            $table->dropConstrainedForeignId('filter_city_id');
            $table->dropColumn(['filter_active_days', 'filter_intentions', 'filter_languages', 'filter_interests', 'filter_min_height', 'filter_max_height', 'filter_has_bio', 'filter_min_photos']);
        });
        DB::statement('ALTER TABLE user_preferences DROP CONSTRAINT IF EXISTS user_preferences_filters_check');
        DB::statement('DROP INDEX IF EXISTS profiles_languages_gin');
        DB::statement('DROP INDEX IF EXISTS profiles_interests_gin');
        DB::statement('ALTER TABLE profiles DROP CONSTRAINT IF EXISTS profiles_height_check');
        DB::statement('ALTER TABLE profiles DROP CONSTRAINT IF EXISTS profiles_intention_check');
        Schema::table('profiles', fn (Blueprint $table) => $table->dropColumn(['height_cm', 'intention', 'languages', 'interests']));
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('last_skipped_user_id');
            $table->dropColumn('last_skipped_at');
        });
        Schema::table('likes', fn (Blueprint $table) => $table->dropColumn('is_super'));
        Schema::table('daily_like_usage', fn (Blueprint $table) => $table->dropColumn(['premium_used', 'extra_used', 'super_used', 'undo_used', 'profiles_viewed']));
    }
};
