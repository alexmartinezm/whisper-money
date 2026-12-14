<?php

namespace App\Console\Commands;

use App\Enums\BankingConnectionActionReason;
use App\Enums\BankingConnectionStatus;
use App\Enums\BankingProvider;
use App\Mail\BankingConnectionActionRequiredEmail;
use App\Mail\Drip\BankReconnectEmail;
use App\Mail\Drip\FeedbackEmail;
use App\Mail\Drip\ImportHelpEmail;
use App\Mail\Drip\InactiveNoBankEmail;
use App\Mail\Drip\OnboardingReminderEmail;
use App\Mail\Drip\PromoCodeEmail;
use App\Mail\Drip\WelcomeEmail;
use App\Models\BankingConnection;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class SendTestEmails extends Command
{
    protected $signature = 'email:test {email : The email address to send all test emails to}';

    protected $description = 'Send all application emails to a specific email address for testing';

    public function handle(): int
    {
        $email = $this->argument('email');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("Invalid email address: {$email}");

            return self::FAILURE;
        }

        $this->info("Sending all test emails to: {$email}");
        $this->newLine();

        $user = User::firstOrCreate(
            ['email' => $email],
            [
                'name' => 'Test User',
                'password' => bcrypt('password'),
            ]
        );

        $emails = [
            'Welcome Email' => new WelcomeEmail($user),
            'Feedback Email' => new FeedbackEmail($user),
            'Import Help Email' => new ImportHelpEmail($user),
            'Onboarding Reminder Email' => new OnboardingReminderEmail($user),
            'Promo Code Email' => new PromoCodeEmail($user),
            'Inactive No Bank Email' => new InactiveNoBankEmail($user),
            'Banking Connection Action Required Email (expired consent)' => new BankingConnectionActionRequiredEmail($user, $this->sampleBrokenConnection($user, BankingProvider::EnableBanking, BankingConnectionStatus::Expired), BankingConnectionActionReason::ConsentExpired),
            'Banking Connection Action Required Email (credentials)' => new BankingConnectionActionRequiredEmail($user, $this->sampleBrokenConnection($user, BankingProvider::IndexaCapital, BankingConnectionStatus::Error), BankingConnectionActionReason::AuthFailed),
            'Bank Reconnect Email (one bank)' => new BankReconnectEmail($user, new Collection([
                $this->sampleBrokenConnection($user, BankingProvider::EnableBanking, BankingConnectionStatus::Expired),
            ])),
            'Bank Reconnect Email (several banks)' => new BankReconnectEmail($user, new Collection([
                $this->sampleBrokenConnection($user, BankingProvider::EnableBanking, BankingConnectionStatus::Expired),
                $this->sampleBrokenConnection($user, BankingProvider::IndexaCapital, BankingConnectionStatus::Error),
            ])),
        ];

        foreach ($emails as $name => $mailable) {
            try {
                // Sent now: the drip mailables queue themselves, and the
                // sample connections below are never saved.
                Mail::to($email)->sendNow($mailable);
                $this->info("✓ Sent: {$name}");
            } catch (\Exception $e) {
                $this->error("✗ Failed to send {$name}: {$e->getMessage()}");
            }
        }

        $this->newLine();
        $this->info('All emails sent successfully!');

        return self::SUCCESS;
    }

    /**
     * An unsaved broken connection for the reconnect email, so testing it
     * leaves nothing behind for the reminders to pick up. It carries an id
     * only because the email links to it.
     */
    private function sampleBrokenConnection(User $user, BankingProvider $provider, BankingConnectionStatus $status): BankingConnection
    {
        return (new BankingConnection)->forceFill([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'provider' => $provider,
            'aspsp_name' => $provider === BankingProvider::EnableBanking ? 'BBVA' : 'Indexa Capital',
            'status' => $status,
            'valid_until' => $status === BankingConnectionStatus::Expired ? now()->subDays(12) : null,
            'broken_at' => now()->subDays(12),
        ]);
    }
}
