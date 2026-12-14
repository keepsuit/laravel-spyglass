<?php

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;

/**
 * Never saved: a notifiable for the demo routes.
 */
class Customer extends Model
{
    use Notifiable;

    protected $guarded = [];
}
