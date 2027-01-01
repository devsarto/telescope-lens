package connect

import (
	"errors"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"strings"
	"testing"
)

func TestWhatCanBeReached(t *testing.T) {
	for address, want := range map[string][2]error{ // from the dashboard, and from the command
		"3.120.0.1": {}, "2606:4700::1": {}, "::ffff:3.120.0.1": {}, "64:ff9b::378:1": {},
		"127.0.0.1": {errNear}, "127.9.9.9": {errNear}, "::1": {errNear}, "0.0.0.0": {errNear}, "::": {errNear}, "0.1.2.3": {errNear},
		"10.0.0.1": {errNear}, "172.16.0.1": {errNear}, "192.168.1.1": {errNear}, "fd00:ec2::254": {errNear},
		"100.64.0.1": {errNear}, "192.0.0.8": {errNear}, "198.18.0.1": {errNear}, "255.255.255.255": {errNear}, "240.0.0.1": {errNear},
		"::ffff:127.0.0.1": {errNear}, "::ffff:10.0.0.1": {errNear}, "::127.0.0.1": {errNear}, "64:ff9b::7f00:1": {errNear}, "64:ff9b::a00:1": {errNear},
		"64:ff9b:1::1": {errNear}, "2002:7f00:1::": {errNear}, "2001::1": {errNear}, "fec0::1": {errNear},
		"169.254.169.254": {errNever, errNever}, "fe80::1": {errNever, errNever}, "fe80::1%eth0": {errNever, errNever},
		"::ffff:169.254.169.254": {errNever, errNever}, "64:ff9b::a9fe:a9fe": {errNever, errNever}, "224.0.0.1": {errNever, errNever}, "ff02::1": {errNever, errNever},
	} {
		at := net.JoinHostPort(address, "443")
		if got := [2]error{checkReach(at, false), checkReach(at, true)}; got != want {
			t.Errorf("%s: got %v, want %v", address, got, want)
		}
	}
}

func TestTheAddressesOfThisMachineAreItsOwn(t *testing.T) {
	all, err := net.InterfaceAddrs()
	if err != nil || len(all) == 0 {
		t.Skip("this machine has no address", err)
	}
	for _, a := range all {
		if own := netip.MustParsePrefix(a.String()).Addr().Unmap(); !isOurs(own) {
			t.Errorf("%s is not known", own)
		}
	}
	if isOurs(netip.MustParseAddr("203.0.113.77")) {
		t.Error("a strange address is ours")
	}
}

// The name is one that anybody can point at this machine, whatever it says when it is entered.
func TestNothingNearIsConnectedTo(t *testing.T) {
	asked := false
	server := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { asked = true }))
	defer server.Close()
	_, port, _ := net.SplitHostPort(server.Listener.Addr().String())
	for _, address := range []string{server.URL, "http://localhost:" + port, "http://0.0.0.0:" + port, "http://[::ffff:127.0.0.1]:" + port} {
		_, err := Post(t.Context(), "it", address+"/secret", false, "x")
		if asked || !errors.Is(err, errNear) || !strings.Contains(err.Error(), "lensd connection add") || strings.Contains(err.Error(), "secret") {
			t.Errorf("%s: asked %v, got %v", address, asked, err)
		}
	}
	if _, err := Post(t.Context(), "it", "http://localhost:"+port, true, "x"); err != nil || !asked {
		t.Errorf("from the command: asked %v, got %v", asked, err)
	}
}

func TestAProxyIsNotAskedForWhatTheDashboardAdded(t *testing.T) {
	proxyOf := func(near bool) bool { return newClient(near).Transport.(*http.Transport).Proxy != nil }
	if proxyOf(false) || !proxyOf(true) {
		t.Errorf("a proxy: %v from the dashboard, %v from the command", proxyOf(false), proxyOf(true))
	}
}
