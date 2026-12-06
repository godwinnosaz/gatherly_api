<?php

class Health extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    public function index()
    {
        ResponseHelper::success('API is healthy', [
            'timestamp' => time(),
            'status' => 'online',
            'version' => '1.0.0'
        ]);
    }
}
