# A clean Debian 13 with systemd as the first process. What a new server gets from its owner is in trial.sh.
FROM debian:trixie
ENV container=docker
RUN apt-get update -q \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends systemd systemd-sysv dbus ca-certificates iproute2 procps \
 && rm -f /usr/sbin/policy-rc.d /etc/apt/apt.conf.d/docker-clean \
 && systemctl mask systemd-modules-load.service getty.target \
 && touch /etc/roundcontrol-trial
STOPSIGNAL SIGRTMIN+3
CMD ["/sbin/init"]
