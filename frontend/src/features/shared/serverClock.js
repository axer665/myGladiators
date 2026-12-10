/**
 * Difference between the server clock and this device's clock, measured when a screen arrived, so pages can count
 * server time on their own (tournament clock, doctor countdown) even if the device clock is wrong.
 */
export function serverClockOffset(serverTime, receivedAt = Date.now()) {
  const server = Date.parse(serverTime);
  return Number.isNaN(server) ? 0 : server - receivedAt;
}
