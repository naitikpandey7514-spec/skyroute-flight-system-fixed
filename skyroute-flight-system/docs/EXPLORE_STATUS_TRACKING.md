# Flight Status, Tracking, Route Explorer, and Destinations

## Flight status

- Source: the SkyRoute database only. No live aviation provider is configured, so the page states this at the top of every status.
- Search: by flight number (`X1 101`), route (`DEL-BOM`), or airport code. Without a date, the window is one day back to three days ahead.
- Statuses: scheduled, boarding, departed, in flight, delayed (with minutes), landed, cancelled. These come from staff updates recorded in the database.
- Times: scheduled, estimated (scheduled plus recorded delay), and actual. The actual departure is **estimated** from the schedule and delay, because no recorded departure time exists. The page labels it that way.
- A scheduled flight whose time has passed without an update is flagged as stale. It is not shown as on time.
- Gate, terminal, and baggage carousel are not stored, so the page says they are not configured.
- The status page refreshes every 30 seconds.

## Tracking map

- Shown only for flights with status departed, in flight, or landed.
- The position is **simulated**: linear interpolation between the origin and destination airports, based on the schedule and delay. It is labelled "SIMULATED POSITION" and is not a radar or ADS-B position.
- Remaining distance is the straight-line distance still to fly, and the remaining time is the estimated arrival minus now.
- A live tracking integration would replace the position calculation with a provider call. The status payload already has the shape for it. A provider needs its own credentials, licensing, and attribution.

## Route explorer

- Distances are great-circle distances between the airport coordinates in the database. They are shown as "straight-line".
- Flown-route distance requires an aviation data provider, and road distance and time require a routing provider. Neither is configured, so the explorer marks both as not configured. It does not estimate them.
- Flight time is a rough planning model: distance at 800 km/h cruise plus 35 minutes for taxi and climb. It is labelled as a model, not a schedule.
- The animation moves a marker along the straight line as a demonstration. It is labelled and does not represent a flight.
- Nearby airports are within a radius (default 250 km) from the database.

## Destinations and the trip planner

- 17 destinations and about 50 attractions are seeded. Descriptions and best-time notes are general information and should be reviewed by a travel editor before release.
- Budgets are **illustrative per-person, per-day ranges** in INR. They are labelled as estimates everywhere they appear, and they exclude flights, hotels, transfers, tickets, and insurance.
- Images are colour panels. Licensed photography should be added with attribution before public use.
- The planner ranks attractions by how many of the traveller's interests they match, then places two attractions a day with free time in the evening. It does not use an AI model. An AI suggestion layer is not included.
- Saving a plan needs a signed-in account. Plans are private to the user.
- Admins can create destinations from the Fleet & airports screen. Editing attractions is done in the seed for now.
- No hotel, transfer, ticket, or insurance booking is offered. The pages say so.

## Map tiles

The map uses public OpenStreetMap tiles. Their usage policy applies: heavy production traffic needs a commercial tile provider or a self-hosted server.

## Notifications for delays and cancellations

- Delay and cancellation changes create in-app notifications for affected passengers (Phase 6 and 8).
- Email, SMS, and WhatsApp alerts are not configured. Enabling them needs provider accounts, sender verification, and a consent record per passenger. Messages must not be sent without that consent.

## Known limitations

- No live flight data, so status reflects only what staff record.
- Tracking positions are simulated.
- Attraction information and budgets need editorial review.
- The AI suggestion layer for itineraries is not included.
- Destination editing is create-only in the admin UI.
