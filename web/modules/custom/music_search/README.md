# Tónlistarleit

Drupal-viðbót sem sækir upplýsingar um flytjendur, plötur og lög frá Spotify og Discogs. Notandinn velur hvaða upplýsingar á að nota frá hvorri veitu og vistar þær sem efni á vefnum.

## Uppsetning

Verkefnið notar Drupal 11, PHP 8.4, Composer og DDEV. Keyrðu eftirfarandi í aðalmöppu verkefnisins:

```sh
ddev start
ddev composer install
```

Við fyrstu uppsetningu úr afriti verkefnisins þarf að flytja inn gagnagrunninn:

```sh
ddev import-db --file=database/db.sql.gz
ddev drush cim -y
ddev drush cr
```

Innflutningurinn kemur í stað núverandi gagnagrunns. Slepptu honum ef þú ert þegar með vefinn uppsettan og vilt halda gögnunum þínum. Myndirnar sem fylgja verkefninu eru í Git undir `web/sites/default/files/2026-12`. Heildarafrit af `web/sites/default/files` fylgir einnig skilum sem sérstök ZIP-skrá; afþjappaðu henni undir `web/sites/default` ef þörf er á.

Virkjaðu viðbótina ef hún er ekki þegar virk:

```sh
ddev drush en music_search -y
ddev drush cr
```

Undirviðbæturnar `spotify_lookup` og `discogs_lookup` fylgja með og eru nauðsynlegar. Staðbundni vefurinn er á `http://music-database.ddev.site`.

## API-lyklar og stillingar

Opnaðu `/admin/config/services/music-search` sem stjórnandi.

- **Spotify:** settu inn Client ID og Client secret úr Spotify Developer-aðgangi.
- **Discogs:** settu inn persónulegt API-token úr Discogs-aðgangi.
- Vistaðu stillingarnar. Auður lykilreitur heldur fyrra gildi. Hakaðu við hreinsun ef þú vilt fjarlægja lykla.

Lyklar eru vistaðir í `web/sites/default/settings.secrets.php`. Sú skrá er undanskilin Git og lyklarnir fara ekki í útfluttar Drupal-stillingar. `settings.local.php` hleður skránni inn. Ef lyklarnir eru settir inn handvirkt má nota `settings.secrets.example.php` sem fyrirmynd. Ekki setja raunverulega lykla í dæmaskrána.

Ef vistun lyklanna mistekst þarf að athuga skrifréttindi á leyndarmálaskránni eða möppunni hennar. Ekki leysa það með því að gefa öllum skrifréttindi.

## Efnisgerðir og reitatengingar

Á sömu stillingasíðu velurðu efnisgerð og reiti fyrir hverja tegund gagna. Viðbótin býr ekki sjálf til efnisgerðirnar. Þær fylgja gagnagrunni þessa verkefnis en þarf að útbúa á öðrum vef.

| Gögn | Sjálfgefin efnisgerð | Sjálfgefnir reitir |
| --- | --- | --- |
| Flytjandi | `artist` | `title`, `field_bio`, `field_profile_image`, `field_website`, `field_members` |
| Plata | `album` | `title`, `field_description`, `field_album_image`, `field_publishing_year`, `field_genre`, `field_publisher`, `field_artist`, `field_songs` |
| Lag | `song` | `title`, `field_length` |

Allar þrjár efnisgerðirnar þurfa einnig reiti fyrir Spotify- og Discogs-auðkenni. Sjálfgefin nöfn eru `field_spotify_id` og `field_discogs_id`. Notaðu textareiti fyrir auðkennin; Discogs-auðkenni laga getur til dæmis verið `72028:1`.

Heiti og auðkenni beggja veitna eru skyldutengingar. Fyrir aðrar upplýsingar má velja **Ekki vista**. Tengingareitir fyrir flytjanda, útgefanda, meðlimi og lög þurfa að vísa á viðeigandi efnisgerðir. Útgefandareiturinn þarf að hafa leyfða efnisgerð valda.

Myndareitir vísa á Media. Myndainnflutningurinn gerir ráð fyrir Media-gerðinni `image` með reitnum `field_media_image`. Tónlistarstefnur nota flokkunarorðasafnið `music_genre`. Þessi nöfn eru föst í innflutningskóðanum og þarf að hafa til staðar ef þessir möguleikar eru notaðir á öðrum vef.

Valið **Birta innflutt efni** ræður því hvort nýjar færslur birtast strax.

## Notkun

1. Opnaðu `/admin/content/music-search` eða veldu **Tónlistarleit – sækja gögn** undir **Content**.
2. Veldu **Spotify** eða **Discogs** og hvort þú viljir finna flytjanda, plötu eða lag.
3. Skrifaðu að minnsta kosti tvo stafi og ýttu á **Leita**. Veldu rétta niðurstöðu úr listanum og ýttu á **Velja upplýsingar**.
4. Veldu samsvarandi færslu hjá hinni veitunni og ýttu á **Sækja samanburð**. Athugaðu flytjanda og útgáfu; sama platan getur verið til í mörgum útgáfum.
5. Myndir birtast sem forskoðun í töflunni. Strik merkir að upplýsingar vanti. Veldu Spotify eða Discogs fyrir hvern reit. Einnig má sleppa valfrjálsum upplýsingum eða nota aðeins upphaflegu veituna.
6. Ýttu á **Vista**. Þá opnast vistaða færslan.

Við innflutning plötu er hægt að vista tengdan flytjanda, útgefanda, lög, tónlistarstefnur og mynd. Viðbótin leitar að færslum með sömu veituaðkenni áður en hún býr til nýjar. Endurtekinn innflutningur getur uppfært fyrirliggjandi færslu, svo farðu yfir valin gögn áður en þú vistar.

Spotify-auðkenni er tilvísun í færslu hjá Spotify. Það setur ekki sjálfkrafa spilara á síðuna.

## Réttindi og bilanir

- Notandi þarf réttindin **Use music search** (`use music search`) til að leita og flytja inn. Veittu þau aðeins hópum sem mega skrá tónlistarefni.
- Stillingasíðan krefst **Administer site configuration** (`administer site configuration`).
- Ef engar niðurstöður birtast skaltu athuga API-lykla, nettengingu og leitarorð. Veldu veitu með skráðum API-lyklum. Báðar tengingar þurfa að virka til að bera saman gögn frá báðum.
- Ef samanburður er tómur skaltu athuga Discogs-lykilinn og hvort samsvarandi útgáfa finnist. Ekki allar upplýsingar eru til hjá báðum veitunum.
- Ef gögn vantar eftir vistun skaltu athuga reitatengingar og leyfðar tilvísanir. Ef mynd vantar getur myndaslóðin verið óaðgengileg.
- Ef veita takmarkar fjölda beiðna skaltu bíða og reyna aftur síðar. Kerfisskilaboð má skoða í Drupal-annálum.

## Helstu skrár

- `src/Form/MusicSearchSettingsForm.php`: API-stillingar og reitatengingar.
- `modules/spotify_lookup/src/SpotifyLookupService.php`: Spotify-tenging.
- `modules/discogs_lookup/src/DiscogsLookupService.php`: Discogs-tenging.
- `src/MusicLookupInterface.php`: sameiginlegt gagnasnið veitna.
- `src/Form/FieldPickerForm.php`: samanburður og val upplýsinga.
- `src/MusicImporter.php`: vistun og tengingar í Drupal.

## Prófanir

Eftirfarandi prófanir nota tilbúin veitugögn, ekki raunveruleg API-köll:

```sh
ddev drush php:script web/modules/custom/music_search/tests/search.php
ddev drush php:script web/modules/custom/music_search/tests/picker.php
ddev drush php:script web/modules/custom/music_search/tests/credentials.php
ddev drush php:script web/modules/custom/music_search/modules/discogs_lookup/tests/lookup.php
```

Prófaðu einnig raunverulega leit að flytjanda, plötu og lagi hjá báðum veitum. Veldu gögn frá hvorri veitu, vistaðu og athugaðu tengingar og veituaðkenni. Endurtaktu vistun og staðfestu að sama færsla uppfærist án tvítekningar.

## Notkun á öðrum Drupal-vef

Afritaðu alla `music_search`-möppuna í `web/modules/custom`. Á öðrum vef þarf að virkja viðbótina, útbúa efnisgerðir og reiti samkvæmt kaflanum um reitatengingar, velja þá á stillingasíðunni og skrá eigin API-lykla. Efnisgerðir og reitir verða að vera til áður en innflutningur er notaður.
