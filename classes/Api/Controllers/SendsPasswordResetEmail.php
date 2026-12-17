<?php

declare(strict_types=1);

namespace Grav\Plugin\Api\Controllers;

use Grav\Common\User\Interfaces\UserInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Password reset tokens and the Admin2 reset email, shared by the
 * forgot-password endpoint and the "Send password reset" user action.
 * The using class must also use ResolvesAdminBaseUrl.
 */
trait SendsPasswordResetEmail
{
    /**
     * Store a new 24-hour reset token on the account and return it. Same
     * storage format as the login plugin's Controller::taskForgot, so the
     * token works with either the Admin2 or the site reset page.
     */
    protected function issueResetToken(UserInterface $user): string
    {
        try {
            $randomBytes = random_bytes(16);
        } catch (\Exception) {
            $randomBytes = (string) mt_rand();
        }

        $token = md5(uniqid($randomBytes, true));
        $expire = time() + 86400; // 24 hours

        $user->set('reset', $token . '::' . $expire);
        $user->save();

        return $token;
    }

    /**
     * Send the admin-next password reset email. Self-contained: builds the
     * admin-next reset URL (pointing at its own /reset route, not the Grav
     * frontend login plugin's /reset_password page) and renders via the
     * API plugin's own template so the reset loop never leaves the admin UI.
     */
    protected function sendAdminNextResetEmail(
        UserInterface $user,
        string $token,
        mixed $clientBaseUrl,
        ServerRequestInterface $request,
    ): bool {
        if (!isset($this->grav['Email'])) {
            throw new \RuntimeException('Email service not available.');
        }

        // With require_trusted_host on but no Site Host or Custom Base URL set, the
        // link would be built from the request `Host` and could be pointed at an
        // attacker. Hold it back rather than mail a spoofable token, matching the
        // Login plugin's own send paths (GHSA-262p-56vv-7v5r). Return silently so
        // the neutral forgot-password response cannot be used to enumerate accounts.
        if ($this->trustedHostRequiredButMissing()) {
            $this->grav['log']->error('api.auth: password reset email withheld — require_trusted_host is on but neither plugins.login.site_host nor system.custom_base_url is set.');

            return false;
        }

        $adminBase = $this->resolveAdminBaseUrl($clientBaseUrl, $request);

        $resetLink = rtrim($adminBase, '/')
            . '/reset?user=' . rawurlencode((string) $user->username)
            . '&token=' . rawurlencode($token);

        $cfg = $this->grav['config'];
        $siteHost = (string) ($cfg->get('plugins.login.site_host') ?: ($this->grav['uri']->host() ?? ''));

        $context = [
            'reset_link' => $resetLink,
            'user'       => $user,
            'site_name'  => $cfg->get('site.title', 'Website'),
            'site_host'  => $siteHost,
            'author'     => $cfg->get('site.author.name', ''),
        ];

        $params = [
            'to'   => (string) $user->get('email'),
            'body' => [
                [
                    'content_type' => 'text/html',
                    'template'     => 'emails/api/reset-password.html.twig',
                    'body'         => '',
                ],
            ],
        ];

        /** @var \Grav\Plugin\Email\Email $email */
        $email = $this->grav['Email'];
        $message = $email->buildMessage($params, $context);
        $email->send($message);

        return true;
    }
}
