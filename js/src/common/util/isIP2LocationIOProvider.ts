/**
 * Whether a record's data came from the IP2Location.io API.
 *
 * IP2Location.io asks forums using it without a key or on its Free plan to
 * show "[name] uses IP2Location.io IP geolocation web service." The plan is
 * not known here, so the line is shown for every record from the API, which
 * a paid plan allows too.
 */
export default function isIP2LocationIOProvider(provider: string | null | undefined): boolean {
  if (!provider) {
    return false;
  }

  return provider.trim().replace(/\/+$/, '').toLowerCase() === 'https://api.ip2location.io';
}
