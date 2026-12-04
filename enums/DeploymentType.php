<?php

namespace Clonable\Enums;

enum DeploymentType: string
{
    case UNDEPLOYED = "undeployed"; // When no domain is chosen in setup, default to preview domain
    case SUBDOMAIN = "subdomain";
    case DOMAIN = "domain";
    case SUBFOLDER = "subfolder";
}
