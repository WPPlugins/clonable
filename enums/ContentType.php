<?php

namespace Clonable\Enums;

enum ContentType: string
{
    case TEXT_PLAIN = "text/plain"; // When no domain is chosen in setup, default to preview domain
    case TEXT_HTML = "text/html";
    case APPLICATION_JSON = "application/json";
}
