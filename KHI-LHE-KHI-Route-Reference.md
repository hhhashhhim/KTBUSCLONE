# KHI – LHE – KHI Route Reference

Source: local `kt` database imported from `wwwkaina_kt.sql` on 12 November 2026.  The IDs and addresses below are database values; confirm operational routing before publishing ticket sales.

## Configured route directions

| Direction | Route ID | Route name | Configured via | Required stop order |
| --- | ---: | --- | --- | --- |
| Outbound | 66 | Karachi-Lahore | `MTN,LHE` | Karachi → Uch Sharif Interchange → Khanewal Interchange → Lahore |
| Return | 65 | Lahore-Karachi | `MTN,LHE` | Lahore → Khanewal Interchange → Uch Sharif Interchange → Karachi |

The fare configuration contains each requested consecutive leg for both directions:

| Direction | Configured leg |
| --- | --- |
| Route 66 | Karachi (9) → Uch Sharif Interchange (132) → Khanewal Interchange (40) → Lahore (69) |
| Route 65 | Lahore (69) → Khanewal Interchange (40) → Uch Sharif Interchange (132) → Karachi (9) |

## Schedule IDs

The following schedules are configured against Routes 65 and 66 in the imported database. `hide = 0` means the schedule is not hidden; service dates are historical snapshot values and must be renewed/confirmed before use.

| Route ID | Direction | Schedule ID | Schedule name | Departure time | Start date | End date | Hide |
| ---: | --- | ---: | --- | --- | --- | --- | ---: |
| 66 | Karachi → Lahore | 1473 | MTN,LHE | 18:00 | 2026-03-11 | 2026-05-30 | 0 |
| 66 | Karachi → Lahore | 1523 | MTN,LHE | 18:00 | 2026-03-12 | 2026-03-12 | 0 |
| 66 | Karachi → Lahore | 1580 | MTN,LHE | 23:00 | 2026-04-16 | 2026-07-30 | 0 |
| 66 | Karachi → Lahore | 1626 | Multan | 20:00 | 2026-05-14 | 2026-05-14 | 0 |
| 66 | Karachi → Lahore | 1746 | MTN,LHE | 15:00 | 2026-06-18 | 2026-09-24 | 0 |
| 65 | Lahore → Karachi | 1475 | MTN,LHE | 15:30 | 2026-03-11 | 2026-09-30 | 0 |
| 65 | Lahore → Karachi | 1583 | MTN,LHE | 23:00 | 2026-04-17 | 2026-08-09 | 0 |

Hidden schedules are excluded from the main table: Route 65 schedules `1474`, `1622`; Route 66 schedules `1587`, `1625`.

## Stop and city IDs

| Short code | Database city ID | Database city name | Notes |
| --- | ---: | --- | --- |
| KHI | 9 | Karachi | Multiple active physical terminal records exist. |
| UCH | 132 | Uch Sharif Interchange | This is the configured Uch stop. |
| KHW | 40 | Khanewal Interchange | This is the configured Khanewal stop for Routes 65 and 66. |
| LHE | 69 | Lahore | Multiple active physical terminal records exist. |

> Important: `city_id 41` is a different record named **Khanewal**. It currently has no active terminal record. Use `city_id 40` (**Khanewal Interchange**) for this route sequence.

## Terminal addresses

### Karachi — city ID 9

| Terminal ID | Terminal name | Address |
| ---: | --- | --- |
| 12 | MA Jinnah Saddar Terminal | MA Jinnah Road, Taj Complex Saddar Karachi |
| 13 | KBT Sohrab Goth | Karachi Bus Terminal Sohrab Goth Karachi |
| 18 | Cant Station | Near Cant Railway Station Karachi |
| 19 | Gulistan-E-Johar Office | Flat No 498 Shop No 1 Chishti Nagar Gulistan-E-Johar |
| 20 | Taj Complex Office | Taj Complex A Block Shop No 6 |
| 46 | Baldia Karachi | Kainat Travels Baldia Karachi Terminal |
| 48 | Marora Goth Office | Shahzaib Communication Marora Goth Scheme 33 Karachi |
| 63 | Al-Imran Travels | Harron Behria Colony Sector No-1 Street No 5 Shop No-4 Karachi |
| 64 | Jeewani Terminal | Sachal Road Jeewani Heights Karachi |
| 66 | KT MAIN OFFICE 2 | MA Jinnah Road, Taj Complex Saddar Karachi |
| 77 | Lasbela Chowk Patel Para Office | Abdul Aziz Centre Shop # A.1 Business Recorder Road Garden East Karachi |

### Uch Sharif Interchange — city ID 132

| Terminal ID | Terminal name | Address |
| ---: | --- | --- |
| 91 | Uch Sharif Terminal | Uch Sharif Interchange M5 |

### Khanewal Interchange — city ID 40

| Terminal ID | Terminal name | Address |
| ---: | --- | --- |
| 90 | Khanewal Terminal | Lahore More Khanewal Bypass |

### Lahore — city ID 69

| Terminal ID | Terminal name | Address |
| ---: | --- | --- |
| 78 | Niazi 99 | Chowk Yateem Khana Bund Road Lahore |
| 79 | City District Terminal | Yateem Khana Lahore |
| 80 | GBS Thokar Niaz Baig | General Bus Stand Thokar Niaz Baig Lahore |
| 81 | Raiwind Terminal | Raiwind Road Lahore |

## Implementation identifiers

```text
Outbound: route_id=66, Karachi=9, Uch Sharif Interchange=132,
          Khanewal Interchange=40, Lahore=69

Return:   route_id=65, Lahore=69, Khanewal Interchange=40,
          Uch Sharif Interchange=132, Karachi=9
```

Neither Route 65 nor Route 66 has a physical-terminal mapping in `routes_terminals`; their route-specific terminal mappings are online sales channels. Select the appropriate physical terminal above when configuring a schedule or terminal sequence.
