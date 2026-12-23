<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final readonly class FinanceTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(#[Autowire('%env(FINANCE_MCP_TOKEN)%')] private string $token, #[Autowire('%env(FINANCE_MCP_EMAIL)%')] private string $email)
    {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        if ('' === trim($this->token) || '' === trim($this->email) || !hash_equals($this->token, $accessToken)) {
            throw new BadCredentialsException('Invalid credentials.');
        }

        return new UserBadge($this->email);
    }
}
