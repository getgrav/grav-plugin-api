<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Services;

use Grav\Common\Config\Config;
use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Grav\Plugin\Api\Controllers\TranslatesAdminLabels;
use Grav\Plugin\Api\Exceptions\UnauthorizedException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The admin language chain outside a controller, such as in the router's error responses: the chain of the
 * request's user, exactly as {@see TranslatesAdminLabels} gives it to controllers.
 */
final class AdminLabels
{
    use TranslatesAdminLabels;

    public function __construct(private readonly Grav $grav, private readonly Config $config)
    {
    }

    /**
     * The request user's admin language chain, English when there is no user.
     *
     * @return array<int, string>
     */
    public function languages(ServerRequestInterface $request): array
    {
        return $this->primeAdminLanguages($request);
    }

    private function getUser(ServerRequestInterface $request): UserInterface
    {
        $user = $request->getAttribute('api_user');
        if (!$user instanceof UserInterface) {
            throw new UnauthorizedException();
        }

        return $user;
    }
}
