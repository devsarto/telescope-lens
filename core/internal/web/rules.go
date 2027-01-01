package web

import (
	"errors"
	"net/http"
	"strings"

	"lensd/internal/alert"
)

// rulesForm is what a connection hears of and when. It has a form of its own, so that nobody is asked for a secret again.
type rulesForm struct {
	alert.Rules
	Environments string // with commas between them
	Problem      string // what is wrong with what was sent
}

func newRulesForm(r alert.Rules) rulesForm {
	return rulesForm{Rules: r, Environments: strings.Join(r.Environments, ", ")}
}

// Kinds are the choices for what it hears of.
func (f rulesForm) Kinds() []choice {
	return options(string(f.News),
		alert.Choice{Value: string(alert.AllNews), Label: "New issues and those that came back"},
		alert.Choice{Value: string(alert.NewOnly), Label: "New issues only"},
		alert.Choice{Value: string(alert.BackOnly), Label: "Issues that came back only"})
}

func (f rulesForm) Zones() []choice { return options(f.Zone, zoneChoices()...) }

func zoneChoices() []alert.Choice {
	all := []alert.Choice{{Label: "Choose one"}}
	for _, name := range alert.Zones() {
		all = append(all, alert.Choice{Value: name, Label: strings.ReplaceAll(name, "_", " ")})
	}
	return all
}

func options(current string, all ...alert.Choice) []choice {
	var list []choice
	for _, c := range all {
		list = append(list, choice{c, c.Value == current})
	}
	return list
}

func givenRules(r *http.Request) alert.Rules {
	return alert.Rules{
		News:         alert.News(r.PostFormValue("news")),
		Environments: strings.Split(r.PostFormValue("environments"), ","),
		Quiet:        alert.QuietHours{From: r.PostFormValue("from"), To: r.PostFormValue("to")},
		Summary:      r.PostFormValue("summary"),
		Zone:         r.PostFormValue("zone"),
	}
}

func (w *Web) changeRules(rw http.ResponseWriter, r *http.Request, who visitor) error {
	p, err := w.readConnection(r.Context(), r.PathValue("id"))
	if err != nil {
		return err
	}
	err = readForm(r)
	rules := givenRules(r)
	if err == nil {
		err = w.setUp.SetRules(r.Context(), p.ID, rules)
	}
	if wrong, ok := errors.AsType[*alert.WrongError](err); ok {
		p.RulesForm = newRulesForm(rules)
		p.RulesForm.Problem, p.RulesForm.Environments = wrong.Error(), r.PostFormValue("environments")
		if len(wrong.Hide) > 0 || strings.Contains(p.RulesForm.Environments, "://") { // it can be a secret
			p.RulesForm.Environments = ""
		}
		w.show(rw, http.StatusUnprocessableEntity, who, p.view())
		return nil
	}
	if err == nil {
		http.Redirect(rw, r, p.Address()+"?saved=rules", http.StatusSeeOther)
	}
	return err
}
