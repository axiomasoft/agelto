<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Proxy;

enum ProxyPanel: string
{
    case Acquisition = 'agelto.acquisition';
    case Document = 'agelto.document';
    case Reference = 'agelto.reference';
    case Provider = 'agelto.provider';
    case Notification = 'agelto.notification';
}
