# Music Database

A Drupal 11 site for artists, albums, songs and record labels, run locally with DDEV.
Content can be typed in by hand or fetched from Spotify and Discogs with the custom
Music Search module.

## Setup

Requirements: Docker and [DDEV](https://ddev.com).

```bash
git clone https://github.com/Portalinn/music-database.git
cd music-database
ddev start
ddev composer install
ddev import-db --file=database/db.sql.gz
ddev drush cim -y
ddev drush cr
ddev launch
```

To log in as admin without a password:

```bash
ddev drush uli
```

The content images live in `web/sites/default/files/2026-12/` and are committed, so
albums, artists, ads and label logos show up right after the import.

## API keys (Spotify and Discogs)

The keys are not in the repository. Copy the example file and fill it in:

```bash
cp web/sites/default/settings.secrets.example.php web/sites/default/settings.secrets.php
```

- Spotify: a client ID and client secret from https://developer.spotify.com/dashboard
- Discogs: a personal access token from https://www.discogs.com/settings/developers

`settings.secrets.php` is ignored by git. The keys can also be entered on the settings
page below; values in the secrets file win.

## What is on the site

| Page | Path |
| --- | --- |
| Front page | `/home` |
| Albums, artists, songs, labels | `/albums`, `/artists`, `/songs`, `/publishers` |
| Glossary | `/glossary` |
| Site search (Search API) | `/search` |
| Music search (fetch from Spotify or Discogs) | `/admin/content/music-search` |
| Music search settings and field mapping | `/admin/config/services/music-search` |
| Content waiting for review | `/admin/content/moderated` |

Content types: Album, Artist, Song, Publisher, Advertisement and Basic page. Genres are
a taxonomy vocabulary. URL aliases come from Pathauto patterns.

Roles: Administrator, Content editor and Content writer. Content writers create drafts
that an editor publishes (editorial workflow with Content Moderation).

Ads are shown in random order, so their blocks have caching turned off.

## Music Search module

`web/modules/custom/music_search` with two submodules:

- `spotify_lookup`: looks up artists, albums and tracks on Spotify
- `discogs_lookup`: does the same on Discogs

How it works: search for an artist, album or track, pick a result, then choose field by
field whether each value comes from Spotify or Discogs. The importer saves the choices as
nodes, downloads images into the media library and links artists, albums and songs.
Importing the same item again updates it instead of making a duplicate.

### Tests

The tests use fake data and make no real API calls:

```bash
ddev drush php:script web/modules/custom/music_search/tests/search.php
ddev drush php:script web/modules/custom/music_search/tests/picker.php
ddev drush php:script web/modules/custom/music_search/tests/credentials.php
ddev drush php:script web/modules/custom/music_search/modules/discogs_lookup/tests/lookup.php
```

## Configuration

All configuration is exported to `config/sync` (outside the web root). After changing
settings in the admin UI, export and commit:

```bash
ddev drush cex -y
```

After pulling changes from others, import:

```bash
ddev drush cim -y
```

To update the database dump in the repository:

```bash
ddev export-db --file=database/db.sql.gz
```
