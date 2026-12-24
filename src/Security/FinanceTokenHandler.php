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
    private const string PURPOSE = 'finance-mcp-user:';

    public function __construct(#[Autowire('%env(FINANCE_MCP_TOKEN)%')] private string $token, #[Autowire('%env(FINANCE_MCP_EMAIL)%')] private string $email, #[Autowire('%kernel.secret%')] private string $secret)
    {
    }

    /** A token for one user's Hatfield sessions, derived from the app's own secret so nothing is stored. Clients know FINANCE_MCP_TOKEN, so that one must not sign. */
    public function tokenFor(User $user): string
    {
        if ('' === trim($this->secret)) {
            throw new \LogicException('Configure APP_SECRET.');
        }
        $email = $user->getUserIdentifier();

        // Bearer tokens allow padding only at the end.
        return rtrim(base64_encode($email), '=').'.'.$this->sign($email);
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        [$encoded, $signature] = [...explode('.', $accessToken, 2), ''];
        $email = base64_decode($encoded, true);
        if ('' !== trim($this->secret) && false !== $email && hash_equals($this->sign($email), $signature)) {
            return new UserBadge($email);
        }
        if ('' === trim($this->token) || '' === trim($this->email) || !hash_equals($this->token, $accessToken)) {
            throw new BadCredentialsException('Invalid credentials.');
        }

        return new UserBadge($this->email);
    }

    private function sign(string $email): string
    {
        return hash_hmac('sha256', self::PURPOSE.$email, $this->secret);
    }
}
