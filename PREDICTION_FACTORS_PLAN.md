# Prediction factors plan

Status: **built November 29, 2026** (current forecast model `weekday-level-v4`). Requested November 27, 2026.

What shipped:

- `holidays` table seeded with 2026 and 2027 (dates set by proclamation marked unconfirmed), editable in
  **Settings → Holidays**. `HolidayCalendar` tags each date: payday + long weekend, long weekend (incl. its
  eve), holiday, near payday, or regular.
- `ProductionDemandModel`: learned uplift per kind of day (shrunk toward 1 while examples are few), recent
  weeks weighted more (6-week half-life), extreme days capped, and a bias correction. A back-test picks the
  weekday average, the old payday/rain matching, or the factor model, whichever has the lowest recent error.
- Stock suggestions scale with the uplift; the Production Forecast page and Predictions report show the
  special-day tag, the uplift, and the average bias.

**Tuning (November 28, 2026, model `weekday-tuned-v3`).** On real data the fixed v2 settings did slightly worse
than the weekday average (₱3,412.69 vs ₱3,369.56). Each forecast run now back-tests 144 settings on the
store's own sales (recency half-life none/8/4 weeks; special days none/long weekends and holidays/all;
cap on/off; bias correction on/off; 50% or 100% blend with the weekday average; rain matching on/off),
predicting every past day from earlier days only. The best setting is used only if it beats the weekday
average by at least 3%; among near-ties the simplest wins. The replay re-tunes as sales accumulate (about
1 second for a full replay).

**Recent trend (November 29, 2026, model `weekday-level-v4`, now the default).** Analysis of the replay export
showed sales falling from about ₱18,400 a day in July to ₱14,300 in November, so an all-history weekday average
kept forecasting too high. The forecast now takes the average of the last 12 service dates as the current level,
keeps each weekday's usual share, and blends that 70/30 with the weekday average. It is used unless its back-test
is more than 3% worse than the weekday average. Each forecast also shows a likely range (where the middle 60% of
past days landed around a similar forecast), the Production Forecast page shows a weekend total, and the
Predictions report scores "in likely range". Prep scales with the trend. On the June–November replay:

| Model | Hits (±10%) | Avg error | Bias | In likely range |
| --- | --- | --- | --- | --- |
| Weekday average | 24 / 61 | ₱3,369.56 | −₱634 | |
| Recent trend (v4) | 24 / 61 | ₱3,269.22 | −₱255 | 32 / 52 |

**Recency, stock and money (November 29, 2026, model `weekday-recency-v5`, now the default).** The replay export
from production (`predictions-replay-latest`) was made with `weekday-baseline-v1` on every date: the trend model
was not running there. Check `FORECAST_MODE` on the server (unset now means `recency`) and re-run the replay.

- **Recency-weighted level.** Every past service date counts, scaled by its weekday's usual share, with weights
  that halve every 14, 21 or 28 days (tuned on the store's last 28 back-test dates). No 12-day cliff and no fixed
  70/30 blend. The tuner uses whichever of v5 and v4 back-tests better, unless both are over 3% worse than the
  weekday average.
- **Sold-out days (stock movements).** `StockSignals::soldOutDays` flags a date when a sale ran a tracked recipe
  ingredient below one serving more than an hour before closing and it was not restocked that day. The till
  refuses orders then, so those sales show stock, not demand. The tuner tries leaving them out of the level and
  keeps that only if it lowers the error. Product prep counts a sold-out date as at least that product's busy day.
  Snapshots and the CSV export get a `sold_out` column, and the Predictions report counts sold-out misses.
- **Stock check.** The Production Forecast page compares each date's suggested prep with stock on hand (earlier
  dates first, no restocks): what to buy, what Food to make, the cost to cover it, and which products stock limits.
- **Money (financial expenses).** From the last 28 days: food cost % (COGS ledger, or stock purchases until it
  has entries), operating expenses and payroll per service date, and break-even sales. Each date shows expected
  food cost, gross profit and profit after expenses, and warns when the estimate is below break-even.

Expenses are used for the money check and not as a sales predictor: spending follows sales, so feeding it back
in would not tell the forecast anything new. On the June–November export's actual sales (simulated replay,
re-tuned before every date):

| Model | Hits (±10%) | Avg error | Bias |
| --- | --- | --- | --- |
| Weekday average (what production ran) | 24 / 62 | ₱3,376 | −₱685 |
| Recent trend (v4) | 24 / 62 | ₱3,265 | −₱299 |
| Recency-weighted (v5) | 25 / 62 | ₱3,264 | −₱268 |

v5 is about level with v4 on sales alone. The gain from here is in explaining crash days: sold-out flags will show
how many misses were stock, not customers, once the export has the new column.

**How each day ran, in the export (November 29, 2026).** The replay with v5 live scored 25/62 hits, ₱3,236
average error, −₱260 bias (weekday average: 24/62, ₱3,376, −₱685); Sep–Nov ₱2,980 vs ₱3,231. Machine learning on
calendar inputs, alone or as a correction on top of v5 (ridge, random forest, gradient boosting, walk-forward),
did worse every time, so the next gains need new inputs. The predictions CSV now ends with
`ServiceDayFeatures` columns for every past date, to line up against misses before any feeds the forecast:
shift opened/closed and hours (`deposit_controls`), first/last paid order, paid orders, average order, share of
sales by 6 pm, dine-in/takeout/delivery share (`orders`), staff headcount, staff hours and sales per staff hour
(`service_day_staffing`), reservations and reserved guests, promo running (`advertisements`), stalls rented
(`rental_schedules`), rainy service hours (cached weather only), and products sold out. Next: test each against
the misses with the walk-forward check; record orders refused for lack of stock (today the till blocks them
without a trace); retry machine learning per product or per hour once these inputs exist.

**Rain all evening, night notes, HRIS staffing (November 29, 2026).** The export with those columns showed order
count drives about 79% of the swings (average order barely moves), and rain through the service hours drives
most crashes: 19 nights with 6–7 rainy service hours sold 22% under forecast on average, 13 of them by more than
15%; 8 of the 10 worst misses were such nights. The daily rain total hid it (corr −0.18 vs −0.37 for rainy
hours). Built:

- **Rain-all-evening factor.** `ProductionDemandModel::rainFactor` learns walk-forward how such nights sell
  against the recency forecast (0.807 from 19 nights on the export), shrunk while examples are few and never
  above 1. When the live hourly forecast gives ≥ 50% rain in 6+ service hours, the estimate and prep are scaled
  by it. Replays never see weather ahead, so live snapshots store `forecast_rainy_hours` and `rain_factor`
  (also in the export) to show whether it helps. Best case on the export (rain known): ₱3,236 → ₱3,095.
- **Night notes.** `service_day_notes` + a "Note anything unusual about tonight" checklist step (cashier/admin,
  tonight; admins can note past dates from the Predictions report). Tags: nothing unusual, closed early, opened
  late, short-staffed, ran out of stock, brownout, heavy rain, event nearby, big group order, something else.
  Every tag except "nothing unusual" and "heavy rain" leaves the night out of training. Export column `day_note`.
- **Staffing from the HRIS.** `HrisStaffing`: payroll records have days worked per pay period, not daily
  attendance, so each employee counts on a date as days worked ÷ service dates in the period (capped at 1);
  staff hours use that night's deposit-control shift length (else opening to closing). A figure entered for the
  date overrides it. Used by the export (`staff_source` = hris or manual) and the operating review. A short-staffed
  night shows through its note, not this average.

**December 13th-month / bonus season (December 1, 2026).** The data is June–November only, so the model has never
seen a December — the one month that breaks the trend in PH (13th-month pay due by Dec 24, government/private
bonuses, Christmas parties and catering). The Nov 27 note ("big group / catering order; pay and bonus of govt
employee", +₱6,993 over) was the leading edge. Left alone the recency model, following a falling trend, would
under-forecast December's strong days. Built:

- `HolidayCalendar` tags dates in a configurable December window (`services.forecast.thirteenth_month`, default
  Dec 13–31) as `thirteenth_month`, outranking payday/long-weekend. Setting the uplift to 1.0 turns it off.
- `ProductionDemandModel::seasonalUplift` applies the admin starting uplift (default +20%, `FORECAST_THIRTEENTH_MONTH_UPLIFT`)
  while there is no December history, and learns the real uplift (actual ÷ recency forecast, shrunk) once there are
  3+ past December dates — so next year it self-corrects.
- Applied as a multiplier on the recency estimate and the prep scale (works in replay and live, since the calendar
  knows December ahead). Shown on the Production Forecast page and the Predictions report, flagged "estimated" vs
  "learned". Revisit the starting value after the first December weekends.

Single-day swings (coefficient of variation 21–31% by weekday) limit hits to about 1 in 3 for any model built on
these inputs; the range and weekend total are the more useful planning numbers. Closed days have no receipts and
are left out of training and scoring. `FORECAST_MODE=baseline` or `auto` switches back to the earlier models.

Still open: tagging unusual days (catering, short hours) so they are left out; the February/previous
working day payday rule (below); importing older sales history.

## Noted for later (November 29, 2026, not built yet)

From the miss analysis of the June–November replay:

- **Day notes.** An end-of-shift tag for unusual days: closed early, short-staffed, ran out of stock, heavy rain
  during service, event or group order, brownout, closed. Tagged days are left out of training, and repeating
  causes can become factors. The 10 biggest misses were 38% of all error, and several crash days (Nov 20,
  Oct 18, Sep 4) had almost no rain, so the cause is not in the data today.
- **Rain during service hours** instead of the daily total (the weather data already has `rainy_hours`).
- **Reservations as known demand.** Reservations now carry a planned order (built November 29). The Production
  Forecast could add confirmed, unpaid planned items for a date on top of the walk-in estimate, and the
  replay could leave large paid reservation orders out of the walk-in training so one big platter order does
  not inflate the next forecast. Needs a few weeks of reservation data first.

## Why

The replay report (June 1 – November 28, 2026) shows the sales forecast is weak:

- 25 of 61 completed days were hits (within 10% of the estimate); 36 were misses.
- Average absolute error ₱3,322.93, barely better than a plain same-weekday average (₱3,369.56).

Today the model (`ProductionDemandModel`) averages past sales from the same weekday, weighting days that
match on two things only: near payday (within 3 days of the 15th or 30th) and rain. It knows nothing about
holidays.

The owner's observation: **when payday meets a long weekend, sales peak.** The data agrees. October 31
was the biggest miss in the chart, actual well above forecast, and October 31 – November 2 was a long
weekend right after the October 30 payday. November 28–30 is the same pattern (Bonifacio Day Monday on
the November 30 payday).

## What to build

### 1. A factor system admins can extend

A **Forecast factors** settings page listing the factors the forecast uses, each one on/off, so new ones
can be added without rewriting the model. A factor flags a date (true/false, or a category) and the
model uses the flag:

- as a **similarity weight**: past days with the same flag count more, the way payday and rain do now; and
- as an **uplift**: the average ratio of actual sales to the weekday baseline on past flagged days,
  applied to the estimate once there are enough examples (e.g. at least 3). Until then, an optional
  admin-entered starting uplift (e.g. +25%).

Built-in factors to start with: payday, near payday, rain (existing), holiday, long weekend, and
**payday + long weekend** (the peak case). Later candidates: 13th-month pay (December), school breaks,
local fiesta, promos, and custom one-off events entered by date.

### 2. Philippine holiday calendar

A `holidays` table: date, name, type (`regular`, `special_non_working`, `special_working`), and
whether it is confirmed. Admins can edit it in Settings, because:

- the list is set each year by presidential proclamation, and
- Eid'l Fitr and Eid'l Adha dates, and sometimes others, are announced close to the date, and
  holidays are occasionally moved ("holiday economics").

Seed each year from the official proclamation. Draft 2026 list (dates marked * must be checked against
the proclamation before seeding):

| Date | Day | Holiday | Type |
| --- | --- | --- | --- |
| Jan 1 | Thu | New Year's Day | Regular |
| Feb 17 | Tue | Chinese New Year | Special |
| Mar 20* | Fri | Eid'l Fitr | Regular |
| Apr 2 | Thu | Maundy Thursday | Regular |
| Apr 3 | Fri | Good Friday | Regular |
| Apr 4 | Sat | Black Saturday | Special |
| Apr 9 | Thu | Araw ng Kagitingan | Regular |
| May 1 | Fri | Labor Day | Regular |
| May 27* | Wed | Eid'l Adha | Regular |
| Jun 12 | Fri | Independence Day | Regular |
| Aug 21 | Fri | Ninoy Aquino Day | Special |
| Aug 31 | Mon | National Heroes Day | Regular |
| Nov 1 | Sun | All Saints' Day | Special |
| Nov 2* | Mon | All Souls' Day | Special |
| Nov 30 | Mon | Bonifacio Day | Regular |
| Dec 8 | Tue | Immaculate Conception | Special |
| Dec 24* | Thu | Christmas Eve | Special |
| Dec 25 | Fri | Christmas Day | Regular |
| Dec 30 | Wed | Rizal Day | Regular |
| Dec 31* | Thu | Last day of the year | Special |

### 3. Long-weekend flag

A **long weekend** is a run of 3 or more consecutive days off (Saturdays, Sundays, regular and special
non-working holidays) that contains at least one holiday. Flag every day in the run, plus the evening
before it starts as an optional "eve" flag, since people often eat out the night a break begins.

**Payday + long weekend** is set when a payday falls inside the run or within 3 days before it.

From the draft list, 2026 long weekends:

| Long weekend | Days | Payday |
| --- | --- | --- |
| Mar 20–22 (Eid'l Fitr) | 3 | |
| Apr 2–5 (Holy Week) | 4 | Mar 30 |
| May 1–3 (Labor Day) | 3 | Apr 30 |
| Jun 12–14 (Independence Day) | 3 | |
| Aug 21–23 (Ninoy Aquino Day) | 3 | |
| Aug 29–31 (National Heroes Day) | 3 | Aug 30 |
| Oct 31 – Nov 2 (All Saints/Souls) | 3 | Oct 30 |
| Nov 28–30 (Bonifacio Day) | 3 | Nov 30 |
| Dec 24–27 (Christmas) | 4 | |

### 4. Payday rule to settle

The code treats the 15th and 30th as paydays. Two gaps to decide on:

- **February** has no 30th, so it currently has no second payday. Use the last day of the month.
- When payday lands on a weekend or holiday, many employers pay on the previous working day. Make this
  a setting.

## Where it goes in the code

- `ProductionDemandModel::weights()`: add the new flags alongside `near_payday` and `rainy`; apply the
  learned uplift in `estimate()`.
- The day records that feed it (`SalesDayInsights`, `OperatingInsights`, `ForecastSnapshots`): add
  `holiday`, `holiday_type`, `long_weekend`, `long_weekend_eve` and `payday_long_weekend`.
- `WeekdaySalesRank::paydayDistance()` / `SalesDayInsights::isPayday()`: one shared payday rule
  covering the February and previous-working-day cases.
- Predictions report and POS insights: show the flags on each date (e.g. "Payday + long weekend: expect a
  peak") so staff can prep extra stock.

## How to know it worked

Re-run the June-onward replay (`ForecastSnapshots`) with and without the new factors and compare hits and
average absolute error, overall and on flagged days. Keep a factor switched on only if it lowers the
error, the same test the model already uses before trusting payday and rain.
