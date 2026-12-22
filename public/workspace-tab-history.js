const HOME = 'home';

/** Keep tab order independent of the path used to visit those tabs. */
export function createTabHistory() {
  const open = new Set([HOME]);
  let visits = [HOME];
  const current = () => visits.at(-1);
  const previous = () => visits.at(-2) ?? HOME;

  function select(key) {
    if (typeof key !== 'string' || !key.trim() || key === current()) return current();
    open.add(key);
    visits.push(key);
    return key;
  }

  function back() {
    if (visits.length > 1) visits.pop();
    return current();
  }

  function remove(key) {
    if (key === HOME || !open.delete(key)) return current();
    // Closing B in A → B → A must not leave a redundant Back step.
    const remaining = [];
    for (const visit of visits) {
      if (visit !== key && visit !== remaining.at(-1)) remaining.push(visit);
    }
    visits = remaining;
    return current();
  }

  function reset() {
    open.clear();
    open.add(HOME);
    visits = [HOME];
    return HOME;
  }

  return {keys: () => [...open], current, select, previous, back, remove, reset};
}
