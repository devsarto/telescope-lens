package httpin

import (
	"errors"
	"fmt"
	"net/url"
	"strings"
)

// Settings come from the user.
type Settings struct {
	Address string   // where to listen, such as 127.0.0.1:4871; empty turns this package off
	Keys    []string // who may send
	Origins []string // pages that may send, such as https://shop.example.com

	KeyLimit     int // errors in a minute for each key
	AddressLimit int // requests in a minute for each client address
}

// Check says what is wrong with the settings.
func (s Settings) Check() error {
	if s.Address == "" {
		return nil
	}
	if len(s.Keys) == 0 || len(s.Origins) == 0 {
		return errors.New("at least one key and one origin are needed")
	}
	if s.KeyLimit < 1 || s.AddressLimit < 1 {
		return errors.New("the limits must be 1 or more")
	}
	for _, key := range s.Keys {
		if key == "" || strings.Trim(key, "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_") != "" {
			return fmt.Errorf("the key %q may only have letters, digits and _", key)
		}
	}
	for _, origin := range s.Origins {
		if !isOrigin(origin) {
			return fmt.Errorf("the origin %q must be written as a browser sends it: https://shop.example.com, without a path or a slash at the end", origin)
		}
	}
	return nil
}

func isOrigin(s string) bool {
	u, err := url.Parse(s)
	return err == nil && (u.Scheme == "http" || u.Scheme == "https") && u.Hostname() != "" &&
		s == strings.ToLower(u.Scheme+"://"+u.Host)
}
