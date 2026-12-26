#!/bin/bash
# Tries the package on a clean Debian 13 in a container, the way GitHub does it before a release:
#   bash tests/server/docker.sh            about six minutes; the container is removed at the end
#   KEEP=1 bash tests/server/docker.sh     the server stays, without undo.sh: docker exec -it roundcontrol-trial bash
#   DOCKER=podman bash tests/server/docker.sh
#   ROUNDCUBE=/path/roundcubemail-...-complete.tar.gz   an archive that is already here (its checksum is checked anyway)
# Exit code 0: everything works.
set -u
docker=${DOCKER:-docker}
name=roundcontrol-trial
here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
package=$(cd "$here/../.." && pwd)
mounts=(-v "$package:/package:ro" -v /sys/fs/cgroup:/sys/fs/cgroup:rw)
archive=()
if [ -n "${ROUNDCUBE:-}" ]; then
  mounts+=(-v "$ROUNDCUBE:/roundcube.tar.gz:ro")
  archive=(/roundcube.tar.gz)
fi

"$docker" build -q -t "$name" "$here" || exit 1
"$docker" rm -f "$name" >/dev/null 2>&1
"$docker" run -d --name "$name" --hostname trial --privileged --cgroupns=host --tmpfs /run --tmpfs /run/lock "${mounts[@]}" "$name" >/dev/null || exit 1
[ -n "${KEEP:-}" ] || trap '"$docker" rm -f "$name" >/dev/null 2>&1' EXIT

for _ in $(seq 1 60); do
  state=$("$docker" exec "$name" systemctl is-system-running 2>/dev/null)
  case "$state" in running | degraded) break ;; esac
  sleep 1
done
case "$state" in
  running | degraded) ;;
  *) echo "  FAIL: systemd did not start in the container (${state:-no answer})"; "$docker" logs "$name" 2>&1 | tail -n 20; exit 1 ;;
esac
"$docker" exec -e KEEP="${KEEP:-}" "$name" bash /package/tests/server/trial.sh "${archive[@]}"
