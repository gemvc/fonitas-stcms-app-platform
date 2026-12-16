<?php

declare(strict_types=1);

use Gemvc\Stcms\Service\ResponseProfile;
use Gemvc\Stcms\Service\Upstream;

// No remote operations are exposed yet. Pin the central service to ordinary JSON.
return ['fonitas' => new Upstream($_ENV['API_BASE_URL'], ResponseProfile::Json)];
