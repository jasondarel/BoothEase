<?php

namespace App\Console\Commands;

use App\Services\BookingStatusService;
use Illuminate\Console\Command;

class UpdateBookingStatuses extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bookings:update-statuses';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update booking statuses based on associated event date and time';

    /**
     * Execute the console command.
     */
    public function handle(BookingStatusService $bookingStatusService)
    {
        $counts = $bookingStatusService->syncStatuses();

        $cancelledCount = $counts['cancelled'];
        $rejectedCount = $counts['rejected'];
        $ongoingCount = $counts['ongoing'];
        $completedCount = $counts['completed'];

        $total = $ongoingCount + $completedCount + $cancelledCount + $rejectedCount;

        $this->info("Updated {$total} booking(s):");
        $this->info("- {$cancelledCount} unpaid booking(s) cancelled after 3 hours");
        $this->info("- {$rejectedCount} pending booking(s) rejected when event started");
        $this->info("- {$ongoingCount} booking(s) set to 'ongoing'");
        $this->info("- {$completedCount} booking(s) set to 'completed'");

        return Command::SUCCESS;
    }
}
