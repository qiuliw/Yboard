<?php

namespace Plugin\IpExits\Controllers;

use App\Http\Controllers\Controller;

class LatencyController extends Controller
{
    public function routeLatencies()
    {
        return $this->success([]);
    }
}
