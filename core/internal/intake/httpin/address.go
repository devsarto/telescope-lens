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
	if isNear(address) {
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

// isNear is true for this server and a private network, where the user's own proxy is.
func isNear(address netip.Addr) bool { return address.IsLoopback() || address.IsPrivate() }

// hidesClients is true when a proxy passed this request on and did not say for whom.
func hidesClients(r *http.Request) bool {
	from, err := netip.ParseAddrPort(r.RemoteAddr)
	return err == nil && isNear(from.Addr().Unmap()) && len(r.Header.Values("X-Forwarded-For")) == 0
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
