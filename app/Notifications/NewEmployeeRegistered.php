<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Notification;

class NewEmployeeRegistered extends Notification
{
    public function __construct(public User $employee)
    {
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'employee_registered',
            'title' => 'Registrasi karyawan baru',
            'message' => "{$this->employee->name} mendaftar dan menunggu persetujuan.",
            'user_id' => $this->employee->id,
            'email' => $this->employee->email,
            'url' => '/admin/pengguna',
        ];
    }
}
