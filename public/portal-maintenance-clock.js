export function createMaintenanceClock({startedAt, endsAt, serverNow}, now = () => performance.now()) {
  const received = now();
  const duration = endsAt - startedAt;
  return () => {
    const milliseconds = Math.max(0, Math.min(duration, endsAt - serverNow - (now() - received)));
    const seconds = Math.ceil(milliseconds / 1000);
    const values = [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60];
    return {seconds, text: values.map(value => String(value).padStart(2, '0')).join(':'), progress: milliseconds / duration};
  };
}
