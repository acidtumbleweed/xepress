<?php

namespace Xepress\Update;

/**
 * The public keys xepress releases are signed with (Ed25519, base64). `php bin/deploy release-key` makes a key pair:
 * the secret half stays on the release maker's computer, the public half is added here. A site only installs an update
 * signed by one of these keys, so whoever controls the download (or the GitHub account) still can't push code to sites.
 * Keep the old key listed for a while when moving to a new one.
 */
final class ReleaseKeys
{
    public const KEYS = [
        'qp6LWRsueSp2FJRAFQHyrwOEMKPeEY5e39a2ShyWXnQ=',
    ];
}
