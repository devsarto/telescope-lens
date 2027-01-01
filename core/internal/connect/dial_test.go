package connect

import (
	"errors"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestWhatCanBeReached(t *testing.T) {
	none := func() ([]net.Addr, error) { return nil, nil }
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
		if got := [2]error{checkReach(at, false, none), checkReach(at, true, none)}; got != want {
			t.Errorf("%s: got %v, want %v", address, got, want)
		}
	}
}

// A server often has a public address of its own, which is as near as 127.0.0.1.
func TestTheAddressesOfThisMachineAreItsOwn(t *testing.T) {
	ours := func() ([]net.Addr, error) {
		return []net.Addr{&net.IPNet{IP: net.ParseIP("3.120.0.1"), Mask: net.CIDRMask(24, 32)}, &net.IPNet{IP: net.ParseIP("2606:4700::1"), Mask: net.CIDRMask(64, 128)}}, nil
	}
	for address, want := range map[string]error{"3.120.0.1": errNear, "::ffff:3.120.0.1": errNear, "2606:4700::1": errNear, "3.120.0.2": nil, "2606:4700::2": nil} {
		at := net.JoinHostPort(address, "443")
		if got := checkReach(at, false, ours); got != want {
			t.Errorf("%s: got %v, want %v", address, got, want)
		}
		if got := checkReach(at, true, ours); got != nil {
			t.Errorf("%s from the command: got %v", address, got)
		}
	}
	unknown := func() ([]net.Addr, error) { return nil, errors.New("no list") }
	if checkReach("3.120.0.9:443", false, unknown) != errNear {
		t.Error("when this machine does not know its addresses, everything is allowed")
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
