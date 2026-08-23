<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Separate the two companies a ride can involve.
     *
     * `company_id` was doing double duty: the société that BOOKED the ride,
     * and — when assignDriver overwrote it — the company EMPLOYING the
     * driver. Those are different questions ("what did this société spend"
     * vs "what did this fleet's drivers earn") and a single column cannot
     * answer both.
     *
     * From here: `company_id` is the booking société, `driver_company_id`
     * is the driver's employer.
     */
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->foreignId('driver_company_id')->nullable()->after('company_id')
                ->constrained('companies')->onDelete('set null');

            $table->index('driver_company_id');
        });

        // Existing rides carry the driver's employer in company_id whenever
        // a driver was assigned, because assignDriver used to overwrite it.
        // Copy it across so historical rides answer the new question too.
        DB::table('rides')
            ->whereNotNull('driver_id')
            ->update([
                'driver_company_id' => DB::raw(
                    '(select company_id from driver_profiles where driver_profiles.id = rides.driver_id)'
                ),
            ]);

        // Now clear the old meaning out of company_id. Under the new rule it
        // holds the société that BOOKED, which store() only ever sets for a
        // company-type customer — so on a ride booked by anyone else the
        // value is the driver's employer left behind by the old overwrite,
        // and it now lives in driver_company_id.
        //
        // The condition mirrors User::isCompany() exactly.
        DB::table('rides')
            ->whereNotNull('company_id')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('users')
                    ->join('user_types', 'user_types.id', '=', 'users.user_type_id')
                    ->whereColumn('users.id', 'rides.customer_id')
                    ->where('user_types.name', 'company');
            })
            ->update(['company_id' => null]);

        // Rides a société itself booked keep a company_id, but it may be the
        // WRONG one: if a driver from another company was assigned, the old
        // overwrite replaced the booker with the driver's employer and the
        // original is not recoverable from the ride.
        //
        // Rebuild it from the customer's own company membership. Only users
        // belonging to exactly one active company are touched — with several,
        // there is no way to tell which one booked, so those rows are left
        // for a human rather than guessed at.
        $unambiguous = DB::table('company_user')
            ->where('is_active', true)
            ->whereNull('left_at')
            ->groupBy('user_id')
            ->havingRaw('count(*) = 1')
            ->pluck(DB::raw('min(company_id)'), 'user_id');

        foreach ($unambiguous as $userId => $companyId) {
            DB::table('rides')
                ->where('customer_id', $userId)
                ->update(['company_id' => $companyId]);
        }
    }

    public function down(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->dropConstrainedForeignId('driver_company_id');
        });
    }
};
