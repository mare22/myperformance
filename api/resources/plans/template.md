---
plan: Spring 10K block
start: 2027-03-01
end: 2027-03-14
goal_race: null
---

# Spring 10K block

Everything outside the plan fences is prose: it is kept exactly as written and shown with the
plan, and nothing in it is read as data. Write conditions and advice here in plain words.

## The header

The block between the two `---` lines at the very top holds flat `key: value` lines:

- `plan` the plan's name. Together with `start` it is what the plan is known by: bring the same
  name and start in again and that plan is updated, not copied.
- `start` and `end` the first and the last day, as `YYYY-MM-DD`.
- `goal_race` the short name (slug) of a race that is already on your Season screen, or `null`.
- `status` is optional. Without it the dates decide (upcoming, active, then archived); `draft`
  keeps the plan aside and `archived` retires it.

## Goal

Run 10 km under 50 minutes on 14 March. Two harder sessions a week, the long run on Sunday.

## How a week is written

Each week is one fenced block that opens with three backticks and the word plan. The opening line
names the week:

- `dates=2027-03-01..2027-03-07` the first and the last day (required)
- `week=1` the week's number (optional; without it weeks are numbered by date)
- `kind=build` one of build, deload, peak, taper, race, recovery, ceiling (optional)
- `load_target=200-260` the band the week's training load should land in (optional)

Inside is a table with six columns, one row per session. The header words are free; the order of
the columns is what counts:

1. Date: `2027-03-02`, or `2027-03-06..2027-03-07` for a session that spans days.
2. Sport: a Strava sport type (`Run`, `TrailRun`, `Ride`, `Walk`, `Hike`, `Swim`,
   `WeightTraining`...) or `Rest`.
3. Dose: `10km`, a band `6-8km`, a ceiling `<=8km`, a time `45min` or `1.5h`, or `-` for none.
4. Load: `60`, an estimate `~60`, or `-` when you do not want to put a number on it. A dash is
   not a zero.
5. Tags, comma separated, or `-`: `key` (a session that matters; it has to happen on its day),
   `flex:1` (how many days late it may still count; 2 unless you say otherwise), `ceiling` (the
   dose is an upper limit), `start:07:30`, `strength:A` (which gym session), `skip:illness`
   (travel, illness, injury, work, choice, weather, other).
6. Session: what to do. Its first sentence is the session's title.

The first sentence of a quote (`>`) above the fence is the week's purpose. Two sessions on one
day are two rows with the same date.

# Weeks

## Week 1: getting started

> Find the rhythm of four runs a week. Nothing should feel hard yet.

```plan week=1 dates=2027-03-01..2027-03-07 kind=build load_target=180-240
| Date | Sport | Dose | Load | Tags | Session |
|---|---|---|---|---|---|
| 2027-03-01 | Rest | - | 0 | - | Rest. |
| 2027-03-02 | Run | 8km | ~50 | key, start:07:30 | Intervals 5 x 1 km. Jog 2 min between them. |
| 2027-03-03 | WeightTraining | 45min | - | strength:A | Strength A. |
| 2027-03-04 | Run | 6-8km | ~40 | - | Easy run. Add 4 strides at the end. |
| 2027-03-05 | Rest | - | 0 | - | Rest. |
| 2027-03-06 | Run | <=6km | ~30 | ceiling, flex:1 | Easy, only if the legs feel fresh. |
| 2027-03-07 | Run | 14km | ~85 | key | Long run. Keep the last 3 km steady. |
```

If the intervals feel flat on Tuesday, run them on Wednesday and move the gym to Thursday.

## Week 2: race week

> Less volume, the same sharpness. Arrive rested.

```plan week=2 dates=2027-03-08..2027-03-14 kind=race
| Date | Sport | Dose | Load | Tags | Session |
|---|---|---|---|---|---|
| 2027-03-08 | Rest | - | 0 | - | Rest. |
| 2027-03-09 | Run | 7km | ~45 | key | Tempo 3 x 6 min at race pace. Jog 2 min between them. |
| 2027-03-10 | Walk | 40min | - | - | Easy walk. |
| 2027-03-11 | Run | 5km | ~25 | - | Easy run. |
| 2027-03-12 | Rest | - | 0 | - | Rest. |
| 2027-03-13 | Run | 20min | ~10 | - | Shake-out jog with 3 strides. |
| 2027-03-14 | Run | 10km | ~95 | key, start:10:00 | Race: 10 km. Start at 5:00 per km and hold it. |
```

# After the race

## Recovery

A week of easy running or none at all, then decide what comes next.
