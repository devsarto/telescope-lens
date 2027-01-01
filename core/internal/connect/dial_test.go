package connect

import (
	"errors"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"lensd/internal/reach"
)

// The name is one that anybody can point at this machine, whatever it says when it is entered.
func TestNothingNearIsConnectedTo(t *testing.T) {
	asked := false
	server := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { asked = true }))
	defer server.Close()
	_, port, _ := net.SplitHostPort(server.Listener.Addr().String())
	for _, address := range []string{server.URL, "http://localhost:" + port, "http://0.0.0.0:" + port, "http://[::ffff:127.0.0.1]:" + port} {
		_, err := Post(t.Context(), "it", address+"/secret", false, "x")
		if asked || !errors.Is(err, reach.ErrNear) || !strings.Contains(err.Error(), "lensd connection add") || strings.Contains(err.Error(), "secret") {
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
