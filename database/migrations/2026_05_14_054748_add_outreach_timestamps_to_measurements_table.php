<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            // Walk-in outreach dedupe stamps. Both are NULL on owned rows and on
            // freshly-parked orphans; the listener / reminder job set them after
            // an SMS goes out.
            //
            //   pending_invite_sent_at   — parking-time SMS ("we saved your
            //                              record, sign up to claim it") was
            //                              dispatched. Phone-level dedupe so
            //                              multiple measurements parked to the
            //                              same phone in quick succession don't
            //                              spam.
            //
            //   pending_reminder_sent_at — day-75 expiration reminder went
            //                              out. Marked on every pending row
            //                              for the phone after a successful
            //                              send, so the daily reminder job
            //                              won't re-fire on the same phone.
            //
            // Independent of `deleted_at`: a reaped row no longer matches
            // `pending()` and the columns become inert audit trail.
            $table->timestamp('pending_invite_sent_at')->nullable()->after('confirmed_at');
            $table->timestamp('pending_reminder_sent_at')->nullable()->after('pending_invite_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('measurements', function (Blueprint $table) {
            $table->dropColumn(['pending_invite_sent_at', 'pending_reminder_sent_at']);
        });
    }
};
