package explain

import (
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"slices"
)

// Kind is a way in which providers speak.
type Kind struct {
	Name    string // as it is stored
	Title   string
	Help    string // what a person has to know about it
	Address string // where it is when nothing else is entered
	KeyFree bool   // somewhere else than at Address it can work without a key

	path    string
	headers map[string]string // besides the login, which is the same for all
	// body is what is sent. old is for a provider that does not know the newer name of the limit.
	body func(model string, q Question, old bool) any
	read func(data []byte) (reply, error)
}

// reply is what a provider answered.
type reply struct {
	Text    string
	Cut     bool // it came to a limit
	Refused bool
	In, Out int64 // tokens; 0 when the provider does not tell
}

// Kinds are all there are.
func Kinds() []Kind {
	return []Kind{{
		Name: "anthropic", Title: "Anthropic", Address: "https://api.anthropic.com",
		Help: "A key is made in the Claude Console. Make one for a workspace: one for the whole organization does not work here.",
		path: "/v1/messages", headers: map[string]string{"anthropic-version": "2026-10-21"},
		body: anthropicBody, read: readAnthropic,
	}, {
		Name: "openai", Title: "OpenAI, or another that speaks the same way", Address: "https://api.openai.com/v1", KeyFree: true,
		Help: "For another provider enter its address, such as https://ai.example.com/v1: what it calls the base URL of its OpenAI-compatible API.",
		path: "/chat/completions",
		body: openAIBody, read: readOpenAI,
	}}
}

func kindOf(name string) (Kind, bool) {
	all := Kinds()
	at := slices.IndexFunc(all, func(k Kind) bool { return k.Name == name })
	if at < 0 {
		return Kind{}, false
	}
	return all[at], true
}

type said struct {
	Role    string `json:"role"`
	Content string `json:"content"`
}

func anthropicBody(model string, q Question, _ bool) any {
	return struct {
		Model     string `json:"model"`
		MaxTokens int    `json:"max_tokens"`
		System    string `json:"system"`
		Messages  []said `json:"messages"`
	}{model, maxTokens, q.Instruction, []said{{"user", q.Text}}}
}

func readAnthropic(data []byte) (r reply, err error) {
	var answer struct {
		Content []struct {
			Type string `json:"type"`
			Text string `json:"text"`
		} `json:"content"`
		StopReason string `json:"stop_reason"`
		Usage      struct {
			In  int64 `json:"input_tokens"`
			Out int64 `json:"output_tokens"`
		} `json:"usage"`
	}
	if err := readJSON(data, &answer); err != nil {
		return r, err
	}
	if answer.Content == nil && answer.StopReason == "" {
		return r, errors.New("it has no answer in it")
	}
	for _, part := range answer.Content {
		if part.Type == "text" { // others are what the model thought
			r.Text += part.Text
		}
	}
	r.In, r.Out, r.Refused = answer.Usage.In, answer.Usage.Out, answer.StopReason == "refusal"
	r.Cut = slices.Contains([]string{"max_tokens", "model_context_window_exceeded", "server_timeout", "pause_turn"}, answer.StopReason)
	return r, nil
}

func openAIBody(model string, q Question, old bool) any {
	body := struct {
		Model     string `json:"model"`
		Messages  []said `json:"messages"`
		MaxTokens int    `json:"max_completion_tokens,omitzero"`
		OldMax    int    `json:"max_tokens,omitzero"` // OpenAI refuses it for its newer models, and some others know only this
	}{Model: model, Messages: []said{{"system", q.Instruction}, {"user", q.Text}}}
	if old {
		body.OldMax = maxTokens
	} else {
		body.MaxTokens = maxTokens
	}
	return body
}

func readOpenAI(data []byte) (r reply, err error) {
	var answer struct {
		Choices []struct {
			Message struct {
				Content string `json:"content"`
				Refusal string `json:"refusal"`
			} `json:"message"`
			FinishReason string `json:"finish_reason"`
		} `json:"choices"`
		Usage struct {
			In  int64 `json:"prompt_tokens"`
			Out int64 `json:"completion_tokens"`
		} `json:"usage"`
	}
	if err := readJSON(data, &answer); err != nil {
		return r, err
	}
	if len(answer.Choices) == 0 {
		return r, errors.New("it has no answer in it")
	}
	first := answer.Choices[0]
	return reply{Text: first.Message.Content, Cut: first.FinishReason == "length", In: answer.Usage.In, Out: answer.Usage.Out,
		Refused: first.FinishReason == "content_filter" || first.Message.Refusal != ""}, nil
}

// readJSON takes half an emoji too: one must not cost the answer.
func readJSON(data []byte, into any) error {
	return json.Unmarshal(data, into, jsontext.AllowInvalidUTF8(true))
}
