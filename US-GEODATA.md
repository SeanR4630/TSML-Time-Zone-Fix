# U.S. GeoJSON file selection

For the 50 states and Washington, D.C., the Geoapify archive checked during development contains these **29 canonical region files**, matching the U.S. entries in its [timezone metadata](https://www.geoapify.com/data-share/timezones/timezone-info.json). Download and extract [timezone-geojson.zip](https://www.geoapify.com/data-share/timezones/), then upload the listed files in batches of no more than **20**.

```text
America__Adak.geojson
America__Anchorage.geojson
America__Boise.geojson
America__Chicago.geojson
America__Denver.geojson
America__Detroit.geojson
America__Indiana__Indianapolis.geojson
America__Indiana__Knox.geojson
America__Indiana__Marengo.geojson
America__Indiana__Petersburg.geojson
America__Indiana__Tell_City.geojson
America__Indiana__Vevay.geojson
America__Indiana__Vincennes.geojson
America__Indiana__Winamac.geojson
America__Juneau.geojson
America__Kentucky__Louisville.geojson
America__Kentucky__Monticello.geojson
America__Los_Angeles.geojson
America__Menominee.geojson
America__Metlakatla.geojson
America__New_York.geojson
America__Nome.geojson
America__North_Dakota__Beulah.geojson
America__North_Dakota__Center.geojson
America__North_Dakota__New_Salem.geojson
America__Phoenix.geojson
America__Sitka.geojson
America__Yakutat.geojson
Pacific__Honolulu.geojson
```

For the following U.S. territories, add the corresponding file:

| Coverage | Additional file |
|---|---|
| Puerto Rico and U.S. Virgin Islands | `America__Puerto_Rico.geojson` |
| Guam and Northern Mariana Islands | `Pacific__Guam.geojson` |
| American Samoa | `Pacific__Pago_Pago.geojson` |
| Wake Island | `Pacific__Tarawa.geojson` |

These files are geographic IANA regions. A single New York, Chicago, or Anchorage file does not necessarily cover every area following that broad clock label. Several distinct regions can share today's rules. Follow the current archive/metadata if the provider changes its packaging.

The source files determine coverage. Successfully checking every locally maintained meeting in one report does not establish that all imported meetings or every location in a state is covered. Review filtering counts and unresolved locations as well.
