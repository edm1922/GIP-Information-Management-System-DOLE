/**
 * Reporting-year options for the GIPS dashboard.
 *
 * GIPS started operating in 2026, so the dashboard's reporting-year selector
 * must never offer earlier years (the old code built a fixed six-year window,
 * which listed 2022–2027 in 2027). Options run from the current year down to
 * FIRST_OPERATING_YEAR inclusive, newest first.
 */
export const FIRST_OPERATING_YEAR = 2026;

/**
 * Years offered by the reporting-year selector, newest first.
 *
 * - 2027 → [2027, 2026]
 * - 2026 → [2026]
 * - 2029 → [2029, 2028, 2027, 2026]
 * - current year before 2026 (or an invalid value) clamps to 2026 → [2026]
 *
 * @param currentYear defaults to the current calendar year (browser/local time)
 */
export function getReportingYears(currentYear: number = new Date().getFullYear()): number[] {
  const requested = Number.isFinite(currentYear) ? Math.floor(currentYear) : FIRST_OPERATING_YEAR;
  const latestYear = Math.max(requested, FIRST_OPERATING_YEAR);
  const count = latestYear - FIRST_OPERATING_YEAR + 1;

  return Array.from({ length: count }, (_value, index) => latestYear - index);
}

/** Default reporting year: the current year (never earlier than 2026). */
export function getDefaultReportingYear(currentYear: number = new Date().getFullYear()): number {
  return getReportingYears(currentYear)[0];
}
