package reach

import (
	"errors"
	"net"
	"testing"
)

func TestWhatCanBeReached(t *testing.T) {
	none := func() ([]net.Addr, error) { return nil, nil }
	for address, want := range map[string][2]error{ // from the dashboard, and from the command
		"3.120.0.1": {}, "2606:4700::1": {}, "::ffff:3.120.0.1": {}, "64:ff9b::378:1": {},
		"127.0.0.1": {ErrNear}, "127.9.9.9": {ErrNear}, "::1": {ErrNear}, "0.0.0.0": {ErrNear}, "::": {ErrNear}, "0.1.2.3": {ErrNear},
		"10.0.0.1": {ErrNear}, "172.16.0.1": {ErrNear}, "192.168.1.1": {ErrNear}, "fd00:ec2::254": {ErrNear},
		"100.64.0.1": {ErrNear}, "192.0.0.8": {ErrNear}, "198.18.0.1": {ErrNear}, "255.255.255.255": {ErrNear}, "240.0.0.1": {ErrNear},
		"::ffff:127.0.0.1": {ErrNear}, "::ffff:10.0.0.1": {ErrNear}, "::127.0.0.1": {ErrNear}, "64:ff9b::7f00:1": {ErrNear}, "64:ff9b::a00:1": {ErrNear},
		"64:ff9b:1::1": {ErrNear}, "2002:7f00:1::": {ErrNear}, "2001::1": {ErrNear}, "fec0::1": {ErrNear},
		"169.254.169.254": {ErrNever, ErrNever}, "fe80::1": {ErrNever, ErrNever}, "fe80::1%eth0": {ErrNever, ErrNever},
		"::ffff:169.254.169.254": {ErrNever, ErrNever}, "64:ff9b::a9fe:a9fe": {ErrNever, ErrNever}, "224.0.0.1": {ErrNever, ErrNever}, "ff02::1": {ErrNever, ErrNever},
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
	for address, want := range map[string]error{"3.120.0.1": ErrNear, "::ffff:3.120.0.1": ErrNear, "2606:4700::1": ErrNear, "3.120.0.2": nil, "2606:4700::2": nil} {
		at := net.JoinHostPort(address, "443")
		if got := checkReach(at, false, ours); got != want {
			t.Errorf("%s: got %v, want %v", address, got, want)
		}
		if got := checkReach(at, true, ours); got != nil {
			t.Errorf("%s from the command: got %v", address, got)
		}
	}
	unknown := func() ([]net.Addr, error) { return nil, errors.New("no list") }
	if checkReach("3.120.0.9:443", false, unknown) != ErrNear {
		t.Error("when this machine does not know its addresses, everything is allowed")
	}
}
