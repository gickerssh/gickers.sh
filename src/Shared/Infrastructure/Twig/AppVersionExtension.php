<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Twig;

use App\Shared\Version\AppVersion;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;

final class AppVersionExtension extends AbstractExtension implements GlobalsInterface
{
    public function __construct(
        private readonly AppVersion $appVersion,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getGlobals(): array
    {
        return [
            'app_version' => $this->appVersion->get(),
        ];
    }
}
