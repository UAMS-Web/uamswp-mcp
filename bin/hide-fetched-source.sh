#!/bin/sh
# Filter test output for a public log (#129). Pest prints the source lines around the frame an error
# cspell:ignore fflush
# came from, and the companion plugins in the test site include private ones. Keep an excerpt only
# when its "at <path>:<line>" is a file of this repository; drop every other excerpt.
# Usage: <test command> 2>&1 | bin/hide-fetched-source.sh
exec awk '
{
    plain = $0
    gsub(/\033\[[0-9;]*m/, "", plain)
    if (plain ~ /^[[:space:]]*at [^[:space:]]+:[0-9]+/) {
        hide = (plain !~ /^[[:space:]]*at (tests|includes|admin)[\/\\]/ && plain !~ /^[[:space:]]*at uamswp-mcp\.php:/)
        print
        if (hide) { print "  (source lines hidden: not a file of this repository)" }
        fflush()
        next
    }
    if (hide && index(plain, "▕")) { next }
    print
    fflush()
}
'
