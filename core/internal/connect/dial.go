package connect

import (
	"net"

	"lensd/internal/reach"
)

// Dialer makes every connection of a service. near is what Connect was given. Its errors do not wrap alert.ErrRefused:
// what waits is then kept for a day, for somebody who puts the address right.
func Dialer(near bool) *net.Dialer { return reach.Dialer(near, "lensd connection add") }
