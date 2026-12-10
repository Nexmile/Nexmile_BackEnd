<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banners beyond the home screen, and a count of who saw them.
 *
 * A banner today is something we decided to show. These columns are what turn
 * that into something a restaurant can pay for: a slot on a screen other than
 * home, a label saying it was paid for, and a number to show the person who
 * paid.
 *
 * Deliberately not a campaign table. There are no bids, no budgets and no
 * invoices here, because a flat weekly fee agreed on WhatsApp needs none of
 * them — and until a restaurant has actually paid one, an auction is
 * machinery built for demand that may never arrive. See docs/PROMOTIONS.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            /*
             * Which slot this fills. Defaulting every existing row to the home
             * carousel is the only safe answer — that is where they are today,
             * and a default of anything else would empty the home screen the
             * moment this ran.
             */
            $table->string('placement', 24)->default('home_carousel')->after('alt_text');

            /*
             * Paid placement, which the app must label. Not decoration:
             * undisclosed paid placement is an advertising-standards problem
             * in India, not only a trust one. A house banner stays false.
             */
            $table->boolean('is_sponsored')->default(false)->after('placement');

            /*
             * Who paid for it. Null for our own merchandising, which is most
             * of them. It is here so the weekly conversation — "this is what
             * your slot did" — can be answered from one query rather than
             * from somebody's memory of which banner belonged to whom.
             */
            $table->foreignId('merchant_id')->nullable()->after('is_sponsored')
                ->constrained()->nullOnDelete();

            /*
             * Scope for the category placement: show this only on the biryani
             * screen. Null means every screen of that placement.
             */
            $table->foreignId('cuisine_id')->nullable()->after('merchant_id')
                ->constrained()->nullOnDelete();

            /*
             * The live lookup is placement + active + window, in that order.
             * Without this it is a full scan of a table every customer hits on
             * every screen open.
             */
            $table->index(['placement', 'is_active', 'position']);
        });

        /*
         * One row per banner per day, not one row per impression.
         *
         * An events table is what you build when impressions are the thing
         * being billed and every one has to survive an audit. These are being
         * counted to tell a restaurant owner their slot was seen four thousand
         * times last week, and a counter answers that for a rounding error of
         * the storage — a month of a busy banner is thirty rows rather than
         * several million.
         */
        Schema::create('banner_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('banner_id')->constrained()->cascadeOnDelete();

            // The day in the platform's own timezone, not UTC: a report that
            // splits Friday evening across two rows is not a day's trading.
            $table->date('day');

            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->timestamps();

            // The upsert that counts depends on this, not merely tidiness.
            $table->unique(['banner_id', 'day']);
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banner_stats');

        Schema::table('banners', function (Blueprint $table) {
            $table->dropIndex(['placement', 'is_active', 'position']);
            $table->dropConstrainedForeignId('merchant_id');
            $table->dropConstrainedForeignId('cuisine_id');
            $table->dropColumn(['placement', 'is_sponsored']);
        });
    }
};
