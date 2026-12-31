package httpin

import (
	"net/http"
	"net/netip"
	"strings"
)

// clientAddress is what the limits count by. See the text of this package for the rule.
func clientAddress(r *http.Request) string {
	from, err := netip.ParseAddrPort(r.RemoteAddr)
	if err != nil {
		return ""
	}
	address := from.Addr().Unmap()
	if address.IsLoopback() || address.IsPrivate() {
		if told, ok := lastForwarded(r); ok {
			address = told
		}
	}
	// One customer of an internet provider has a whole /64 of IPv6 to choose from.
	if address.Is6() {
		network, _ := address.WithZone("").Prefix(64) // fails only for more than 128
		return network.String()
	}
	return address.String()
}

func lastForwarded(r *http.Request) (netip.Addr, bool) {
	lines := r.Header.Values("X-Forwarded-For")
	if len(lines) == 0 {
		return netip.Addr{}, false
	}
	line := lines[len(lines)-1]
	address, err := netip.ParseAddr(strings.TrimSpace(line[strings.LastIndex(line, ",")+1:]))
	return address.Unmap(), err == nil
}
