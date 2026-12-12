# Test fixtures

`reference-ships.json` holds 11 ship entries copied verbatim from
[Lycoris-AzurAPI](https://github.com/iujab/Lycoris-AzurAPI) `data/ships.json`
(data version `2026-12-06T19:36:07.248Z`), with only the `skins` and `misc`
fields removed to keep the file small. No values were invented or edited.

The entries were chosen to exercise specific rules:

| game_id | Ship | Why it is in the fixture |
|---|---|---|
| 10117 | Laffey | Destroyer with a retrofit |
| 10706 | Enterprise (Eagle Union CV) | Name shared with 20232 → ambiguity handling |
| 20121 | Javelin | Retrofit; Fleet Tech Tracker "(Retrofit)" rows |
| 20212 | Belfast | Light cruiser with a retrofit, vanguard |
| 20232 | Enterprise (Royal Navy CL) | Second "Enterprise" |
| 20403 | Hood | Battlecruiser without a retrofit (retrofit validation) |
| 30105 | Ayanami | Retrofit; import tests |
| 30505 | Nagato | Battleship, main fleet |
| 30801 | I-19 | Submarine (submarine fleet rules) |
| 31201 | Akashi | Repair ship |
| 40303 | Prinz Eugen | Heavy cruiser, vanguard |

Lycoris-AzurAPI is licensed under GPL-3.0; this data excerpt keeps that
license and attribution. It is unofficial community data, not data from the
game publisher.
