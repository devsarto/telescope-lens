package reach

import (
	"errors"
	"fmt"
	"net"
	"net/netip"
	"slices"
	"syscall"
)

var (
	// ErrNear is for an address in this machine or in a private network, when those are not allowed.
	ErrNear = errors.New("this address leads to the server of Lens itself or into a private network, and what was entered on the " +
		"dashboard may not go there")
	// ErrNever is for what nobody may reach.
	ErrNever = errors.New("this address is only for machines on the same cable or for the inside of a cloud, and Lens never connects to it")
)

// Dialer makes connections. Without near it reaches only the public internet, and its error names the command that can
// enter another address. Each address is checked when it is connected to, and not when somebody enters its name: a name
// can lead somewhere else a moment later.
func Dialer(near bool, command string) *net.Dialer {
	return &net.Dialer{Control: func(_, address string, _ syscall.RawConn) error {
		err := checkReach(address, near, net.InterfaceAddrs)
		if err == ErrNear {
			err = fmt.Errorf("%w. If that is what you want, use the command \"%s\" on the server instead", err, command)
		}
		return err
	}}
}

func checkReach(address string, near bool, ours func() ([]net.Addr, error)) error {
	to, err := netip.ParseAddrPort(address)
	if err != nil {
		return ErrNever
	}
	ip := plain(to.Addr())
	if ip.IsLinkLocalUnicast() || ip.IsMulticast() { // 169.254.169.254 gives away the keys of a server in a cloud
		return ErrNever
	}
	if near || isPublic(ip) && !isOurs(ip, ours) {
		return nil
	}
	return ErrNear
}

var translated = netip.MustParsePrefix("64:ff9b::/96")

// plain finds the IPv4 address inside one of IPv6: a server that has only IPv6 reaches the others that way.
func plain(ip netip.Addr) netip.Addr {
	ip = ip.Unmap().WithZone("")
	if translated.Contains(ip) {
		bytes := ip.As16()
		return netip.AddrFrom4([4]byte(bytes[12:]))
	}
	return ip
}

// notPublic is what netip does not know as private, but what leads into a network, or to an address inside this one.
var notPublic = []netip.Prefix{
	netip.MustParsePrefix("0.0.0.0/8"),
	netip.MustParsePrefix("100.64.0.0/10"), // of a provider, and of networks such as Tailscale
	netip.MustParsePrefix("192.0.0.0/24"),
	netip.MustParsePrefix("198.18.0.0/15"),
	netip.MustParsePrefix("240.0.0.0/4"),
	netip.MustParsePrefix("::/96"), // IPv4 in old and local ways
	netip.MustParsePrefix("64:ff9b:1::/48"),
	netip.MustParsePrefix("2001::/32"),
	netip.MustParsePrefix("2002::/16"),
	netip.MustParsePrefix("fec0::/10"),
}

func isPublic(ip netip.Addr) bool {
	return ip.IsGlobalUnicast() && !ip.IsPrivate() &&
		!slices.ContainsFunc(notPublic, func(p netip.Prefix) bool { return p.Contains(ip) })
}

// isOurs finds the public address of this machine: a firewall in front of it does not see what comes from inside.
func isOurs(ip netip.Addr, ours func() ([]net.Addr, error)) bool {
	all, err := ours()
	return err != nil || slices.ContainsFunc(all, func(a net.Addr) bool {
		own, err := netip.ParsePrefix(a.String())
		return err == nil && own.Addr().Unmap() == ip
	})
}
