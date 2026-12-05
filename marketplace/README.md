# The official plugin marketplace

Every xepress site lists this marketplace in Admin → Plugins → Find plugins until its owner changes the list
(`Marketplace::DEFAULT_SOURCES`: this folder's `plugins.json` on the main branch, through raw.githubusercontent.com).
It's left out of release packages.

| Plugin | Repository |
|---|---|
| Boards (forums) | [acidtumbleweed/xepress-boards](https://github.com/acidtumbleweed/xepress-boards) |
| Code Highlight | [acidtumbleweed/xepress-highlight](https://github.com/acidtumbleweed/xepress-highlight) |
| Magic: The Gathering | [acidtumbleweed/xepress-mtg](https://github.com/acidtumbleweed/xepress-mtg) |

## Publishing a version

1. Raise `version` (and `requires`, if it now needs a newer xepress) in the plugin's `plugin.json`, commit and push.
2. Make its .zip here, named `<slug>-<version>.zip`, from that commit:

   ```bash
   git -C ../xepress-boards archive --prefix=boards/ HEAD -o "$PWD/marketplace/boards-1.1.0.zip"
   ```

3. Update the list (sha256, what it needs) and write the version's `notes` in `plugins.json`:

   ```bash
   php bin/xepress plugin market marketplace
   ```

4. Commit and push to main. Sites see it within a few hours (or at once with *Check again*).

Never change a zip that's already listed: sites check every download against the sha256 in the list. A fix is a
new version. Keep the older zips so a site that can't run the newest one is still offered one that fits.
