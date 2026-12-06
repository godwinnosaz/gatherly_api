<?php

interface SmsProviderFactoryInterface
{
    public function create(array $gateway): SmsProviderInterface;
}