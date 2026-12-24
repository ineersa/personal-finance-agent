<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final readonly class FinanceTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(#[Autowire('%env(FINANCE_MCP_TOKEN)%')] private string $token, #[Autowire('%env(FINANCE_MCP_EMAIL)%')] private string $email)
    {
    }

    /** A token for one user's Hatfield sessions, derived from the shared secret so nothing is stored. */
    public function tokenFor(User $user): string
    {
        if ('' === trim($this->token)) {
            throw new \LogicException('Configure FINANCE_MCP_TOKEN.');
        }
        $email = $user->getUserIdentifier();

        // Bearer tokens allow padding only at the end.
        return rtrim(base64_encode($email), '=').'.'.hash_hmac('sha256', $email, $this->token);
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        [$encoded, $signature] = [...explode('.', $accessToken, 2), ''];
        $email = base64_decode($encoded, true);
        if ('' !== trim($this->token) && false !== $email && hash_equals(hash_hmac('sha256', $email, $this->token), $signature)) {
            return new UserBadge($email);
        }
        if ('' === trim($this->token) || '' === trim($this->email) || !hash_equals($this->token, $accessToken)) {
            throw new BadCredentialsException('Invalid credentials.');
        }

        return new UserBadge($this->email);
    }
}
