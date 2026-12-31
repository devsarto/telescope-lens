package httpin

import (
	"errors"
	"fmt"
	"net"
	"net/url"
	"strconv"
	"strings"
)

// Settings come from the user.
type Settings struct {
	Address string   // where to listen, such as 127.0.0.1:4871; empty turns this package off
	Keys    []string // who may send
	Origins []string // pages that may send, such as https://shop.example.com

	KeyLimit     int // errors in a minute for each key; one client address gets a tenth of it
	AddressLimit int // requests in a minute for each client address
}

// Check says what is wrong with the settings. What could never work is refused here, because nobody would
// notice it later: the errors would just not come.
func (s Settings) Check() error {
	if s.Address == "" {
		if len(s.Keys) > 0 || len(s.Origins) > 0 {
			return errors.New("there are keys or origins, but no address to listen on, such as 127.0.0.1:4871")
		}
		return nil
	}
	if err := checkAddress(s.Address); err != nil {
		return err
	}
	if len(s.Keys) == 0 || len(s.Origins) == 0 {
		return errors.New("at least one key and one origin are needed")
	}
	if s.KeyLimit < 1 || s.AddressLimit < 1 {
		return errors.New("the limits must be 1 or more")
	}
	for _, key := range s.Keys {
		if !isMadeOf(key, letters+"ABCDEFGHIJKLMNOPQRSTUVWXYZ_") {
			return fmt.Errorf("the key %q may only have letters, digits and _", key)
		}
	}
	for _, origin := range s.Origins {
		if err := checkOrigin(origin); err != nil {
			return fmt.Errorf("the origin %q %w", origin, err)
		}
	}
	return nil
}

const letters = "0123456789abcdefghijklmnopqrstuvwxyz"

func isMadeOf(s, bytes string) bool { return s != "" && strings.Trim(s, bytes) == "" }

func checkAddress(address string) error {
	host, port, err := net.SplitHostPort(address)
	if err != nil || host == "" || port == "" {
		return fmt.Errorf("the address %q needs a host and a port: 127.0.0.1:4871, or 0.0.0.0:4871 for every network", address)
	}
	if n, err := strconv.Atoi(port); err != nil || n < 0 || n > 65535 {
		return fmt.Errorf("the address %q has no port from 0 to 65535", address)
	}
	return nil
}

// checkOrigin compares with how a browser writes an origin. Anything else would never be the same.
func checkOrigin(origin string) error {
	u, err := url.Parse(origin)
	if err != nil || u.Scheme != "http" && u.Scheme != "https" || u.Hostname() == "" {
		return errors.New("must begin with https:// or http:// and a name")
	}
	if strings.Contains(u.Host, "*") {
		return errors.New("must be one page's: a * is not possible, so list each")
	}
	if origin != u.Scheme+"://"+u.Host {
		return errors.New("must end after the name or the port: no path, and no / at the end")
	}
	if !isMadeOf(u.Host, letters+".-:[]") {
		return errors.New("must have small letters, and xn-- names for those that are not English, as a browser sends them")
	}
	if u.Scheme == "https" && u.Port() == "443" || u.Scheme == "http" && u.Port() == "80" || strings.HasSuffix(u.Host, ":") {
		return errors.New("must leave out the usual port, as a browser does")
	}
	if port := u.Port(); port != "" {
		if n, err := strconv.Atoi(port); err != nil || n < 1 || n > 65535 || strconv.Itoa(n) != port {
			return errors.New("must have a port from 1 to 65535, without a 0 in front")
		}
	}
	return nil
}
