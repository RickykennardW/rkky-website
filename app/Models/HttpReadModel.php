<?php

namespace App\Models;

trait HttpReadModel
{
    public function getDateFormat()
    {
        return 'Y-m-d H:i:s';
    }

    public function getConnection()
    {
        throw new \LogicException('Use Supabase REST reads and atomic RPC writes. Direct database access is disabled for application models.');
    }
}
