<?php

namespace App\Jobs\Drip;

use App\Enums\DripEmailType;
use App\Models\User;
use App\Models\UserMailLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

abstract class SendDripEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public User $user)
    {
        $this->onQueue('emails');
    }

    abstract protected function emailType(): DripEmailType;

    abstract protected function buildMail(): Mailable;

    /**
     * Dedupe key stored alongside the email type. Emails that may legitimately
     * be sent to the same user more than once override this with a per-send
     * value (e.g. a date); the default makes them one-per-user-ever.
     */
    protected function emailIdentifier(): string
    {
        return $this->emailType()->value;
    }

    /**
     * Every dedupe key one send covers: a single one unless the email bundles
     * several things it could have been sent about separately (several broken
     * bank connections, say). Each is logged after the send, and the send is
     * skipped if any of them already was, so a bundling job returns only the
     * keys it has not sent yet and leaves the already-sent items out of the
     * email.
     *
     * @return list<string>
     */
    protected function emailIdentifiers(): array
    {
        return [$this->emailIdentifier()];
    }

    /**
     * Per-email eligibility checks beyond the shared "can receive" and
     * "not already sent" guards.
     */
    protected function shouldSend(): bool
    {
        return true;
    }

    public function handle(): void
    {
        if (! $this->user->canReceiveEmails()) {
            return;
        }

        if ($this->hasAlreadyBeenSent()) {
            return;
        }

        if (! $this->shouldSend()) {
            return;
        }

        Mail::to($this->user)->send($this->buildMail());

        foreach ($this->emailIdentifiers() as $identifier) {
            UserMailLog::create([
                'user_id' => $this->user->id,
                'email_type' => $this->emailType(),
                'email_identifier' => $identifier,
                'sent_at' => now(),
            ]);
        }
    }

    private function hasAlreadyBeenSent(): bool
    {
        return $this->user->mailLogs()
            ->where('email_type', $this->emailType())
            ->whereIn('email_identifier', $this->emailIdentifiers())
            ->exists();
    }
}
