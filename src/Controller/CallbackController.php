<?php declare(strict_types=1);

namespace Conciar\Shopware\Controller;

use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * Where Conciar sends the merchant after signing in. A browser visit has no admin token, so this only
 * hands the answer to the administration, which finishes the sign-in (AdminController::finish).
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class CallbackController
{
    public function __construct(#[Autowire(service: 'router')] private readonly RouterInterface $router)
    {
    }

    #[Route(path: '/api/conciar/callback', name: 'api.conciar.callback', defaults: ['auth_required' => false], methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $admin = $this->router->getRouteCollection()->get('administration.index')
            ? $this->router->generate('administration.index')
            : $request->getBasePath() . '/admin';

        // After the #, so it isn't sent to a server or written in its log again.
        $response = new RedirectResponse($admin . '#/conciar/connection/index?' . http_build_query([
            'state' => (string) $request->query->get('state'),
            'code' => (string) $request->query->get('code'),
        ]));
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
