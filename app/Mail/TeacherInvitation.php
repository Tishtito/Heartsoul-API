<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent to a newly created teacher with their login and temporary password.
 * Always queued, encrypted on the queue (it carries a password) and only dispatched
 * once the surrounding database transaction has committed.
 */
class TeacherInvitation extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public User $user, public string $temporaryPassword)
    {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your '.config('app.name').' teacher portal account',
        );
    }

    public function content(): Content
    {
        $this->user->loadMissing(['teacher.school:id,name', 'teacher.campus:id,name']);

        return new Content(
            view: 'emails.teacher-invitation',
            with: [
                'name' => $this->user->name,
                'login' => $this->user->email,
                'password' => $this->temporaryPassword,
                'schoolName' => implode(', ', array_filter([
                    $this->user->teacher?->school?->name,
                    $this->user->teacher?->campus?->name,
                ])),
                'portalUrl' => config('attendance.teacher_portal_url'),
            ],
        );
    }
}
