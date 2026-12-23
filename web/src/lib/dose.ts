/**
 * A session's dose as a plan writes it ("13km", "6-8km", "<=8km", "45min", "1.5h"), read into the
 * numbers the plan screens print it from (plan.ts `dose`). The grammar is the plan file's
 * (TrainingPlanFile::parseDose): a number or a band in km, m, min or h, `<=` or `≤` for a ceiling,
 * a point as the decimal mark, spaces allowed. Only the shapes the server accepts are read; a text
 * that is none of them comes back null, and the caller shows it as written. No formatting here.
 */

export interface DoseParts {
  dose_text: string
  distance_min_m: number | null
  distance_max_m: number | null
  duration_min_s: number | null
  duration_max_s: number | null
  is_ceiling: boolean
}

const DOSE = /^(<=|≤)?\s*(\d+(?:\.\d+)?)(?:\s*[-–]\s*(\d+(?:\.\d+)?))?\s*(km|m|min|h)$/i
const FACTOR: Record<string, number> = { km: 1000, m: 1, min: 60, h: 3600 }

/** The dose's numbers in metres or seconds (whole, so 21.1 km is 21100 m), or null: nothing written, a dash, or a shape the plan file does not know. */
export function parseDose(text: string | null | undefined): DoseParts | null {
  const cell = (text ?? '').trim()
  const m = DOSE.exec(cell.replace(/ /g, ''))
  if (!m) return null
  const unit = m[4]!.toLowerCase()
  const f = FACTOR[unit]!
  const lo = Math.round(Number(m[2]) * f)
  const hi = m[3] !== undefined ? Math.round(Number(m[3]) * f) : lo
  const ceiling = m[1] !== undefined
  const distance = unit === 'km' || unit === 'm'
  return {
    dose_text: cell,
    distance_min_m: distance && !ceiling ? lo : null,
    distance_max_m: distance ? hi : null,
    duration_min_s: !distance && !ceiling ? lo : null,
    duration_max_s: !distance ? hi : null,
    is_ceiling: ceiling,
  }
}
