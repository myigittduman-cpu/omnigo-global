#!/bin/bash
set -euo pipefail
umask 077
store=$1
provider=$2
mode=$3
exec /opt/omnigo/panel-vault/manage "$store" "$provider" "$mode"
