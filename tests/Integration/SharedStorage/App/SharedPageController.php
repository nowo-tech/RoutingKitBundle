<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Integration\SharedStorage\App;

use Nowo\RoutingKitBundle\Attribute\Routable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class SharedPageController
{
    #[Routable(name: 'rk_shared_page')]
    public function page(Request $request): Response
    {
        return new Response('page:' . $request->getLocale());
    }
}
