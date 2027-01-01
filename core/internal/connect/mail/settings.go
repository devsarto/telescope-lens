package mail

import (
	"errors"
	"fmt"
	netmail "net/mail"
	"net/netip"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"unicode"

	"lensd/internal/alert"
)

// What encryption can be.
const (
	fromTheStart = "tls"
	startTLS     = "starttls"
	none         = "none"
)

// maxReceivers is well below what every mail server has to take, which is 100. For more there are mailing lists.
const maxReceivers = 50

// Kind is what a person sets up.
func Kind() alert.Kind {
	return alert.Kind{
		Name:  "mail",
		Title: "Mail",
		Help: "Enter what a mail program asks for to send mail: the help of your mail provider has it under “SMTP”, " +
			"and many providers want a password that you make there for one program, called an app password.",
		Fields: []alert.Field{
			{Name: "server", Label: "Mail server, such as smtp.example.com", Target: true},
			{Name: "port", Label: "Port, mostly 465 or 587", Target: true},
			{Name: "encryption", Label: "Encryption", Target: true, Choices: []alert.Choice{
				{Value: fromTheStart, Label: "From the start (TLS), mostly with port 465"},
				{Value: startTLS, Label: "After a greeting (STARTTLS), mostly with port 587"},
				{Value: none, Label: "None: everybody on the way can read the mails"},
			}},
			// Some services, such as Postmark, have one token for the user and the password.
			{Name: "user", Label: "User, empty when the server needs none", CanBeSecret: true},
			{Name: "password", Label: "Password, empty when there is no user", Secret: true},
			{Name: "from", Label: "From, such as Lens <lens@example.com>"},
			{Name: "to", Label: "To, one or more addresses with commas between them"},
		},
		Check: func(given map[string]string) error {
			_, err := read(given)
			return err
		},
		Connect: func(given map[string]string, near bool) alert.Channel {
			return channel{given: given, near: near, timeout: timeout}
		},
	}
}

type settings struct {
	server, port, encryption, user, password string
	from                                     *netmail.Address
	to                                       []*netmail.Address
}

// read never repeats a value: a password may have been put in the wrong place.
func read(given map[string]string) (settings, error) {
	s := settings{server: given["server"], port: given["port"], encryption: strings.ToLower(given["encryption"]),
		user: given["user"], password: given["password"]}
	for name, value := range given {
		if strings.ContainsFunc(value, unicode.IsControl) {
			return s, fmt.Errorf("the setting %s has a character that cannot be shown", name)
		}
	}
	if err := s.checkServer(); err != nil {
		return s, err
	}
	var err error
	if s.from, err = netmail.ParseAddress(given["from"]); err != nil || !canBeUsed(s.from) {
		return s, errors.New("from must be an address such as lens@example.com or Lens <lens@example.com>")
	}
	if s.to, err = netmail.ParseAddressList(given["to"]); err != nil || !canBeUsed(s.to...) {
		return s, errors.New("to must be addresses such as team@example.com, with commas between them")
	}
	if len(s.to) > maxReceivers {
		return s, fmt.Errorf("to has more than %d addresses: make a mailing list of them", maxReceivers)
	}
	return s, nil
}

var serverName = regexp.MustCompile(`^[A-Za-z0-9._:-]+$`) // with : for an IPv6 address

func (s settings) checkServer() error {
	port, err := strconv.Atoi(s.port)
	_, noIP := netip.ParseAddr(s.server)
	switch {
	case !serverName.MatchString(s.server):
		return errors.New("the mail server must be a name such as smtp.example.com, or an IP address")
	case strings.Contains(s.server, ":") && noIP != nil:
		return errors.New("the mail server must be without the port, which is asked for on its own")
	case err != nil || port < 1 || port > 65535:
		return errors.New("the port must be a number from 1 to 65535")
	case !slices.Contains([]string{fromTheStart, startTLS, none}, s.encryption):
		return errors.New("the encryption must be one of: tls, starttls, none")
	case (s.user == "") != (s.password == ""):
		return errors.New("a user needs a password, and a password needs a user")
	case s.password != "" && s.encryption == none && !s.isHere():
		return errors.New("without encryption everybody on the way could read the password: choose tls or starttls")
	}
	return nil
}

// isHere tells a person early. net/smtp knows the same three names, and where they really lead is looked at when sending.
func (s settings) isHere() bool {
	return slices.Contains([]string{"localhost", "127.0.0.1", "::1"}, s.server)
}

// plainAddress leaves out what is allowed but never used, such as spaces and quotes: these could end a command.
var plainAddress = regexp.MustCompile("^[A-Za-z0-9.!#$%&'*+/=?^_`{|}~-]+@[A-Za-z0-9.-]+$")

func canBeUsed(addresses ...*netmail.Address) bool {
	return !slices.ContainsFunc(addresses, func(a *netmail.Address) bool {
		return len(a.Address) > 254 || !plainAddress.MatchString(a.Address)
	})
}
