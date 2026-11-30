<?php

namespace App\Models;

use Illuminate\Notifications\DatabaseNotification;

class CampusNotification extends DatabaseNotification
{
    use HttpReadModel;

    protected $table = 'campus_private.notifications';
}
