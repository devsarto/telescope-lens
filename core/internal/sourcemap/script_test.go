package sourcemap

import (
	"runtime"
	"slices"
	"strings"
	"testing"
)

// around returns the names of the functions around each @ of a script, the innermost first, "-" for one without a name.
func around(t *testing.T, script string) []string {
	t.Helper()
	var at []place
	for {
		before, after, found := strings.Cut(script, "@")
		if !found {
			break
		}
		at = append(at, endOf(before))
		script = before + after
	}
	functions := readFunctions(script)
	var all []string
	for _, p := range at {
		var names []string
		var inside []function
		for _, f := range functions {
			if f.from <= p && p < f.to {
				inside = append(inside, f)
			}
		}
		slices.SortFunc(inside, func(a, b function) int { return int(b.from) - int(a.from) })
		for _, f := range inside {
			name := f.name
			if name == "" {
				name = "-"
			}
			names = append(names, name)
		}
		all = append(all, strings.Join(names, "<"))
	}
	return all
}

func TestFunctions(t *testing.T) {
	for script, want := range map[string]string{
		`function a(){@}@`:            "a ",
		`async function*a(){@}`:       "a",
		`let a=function(){@}`:         "a",
		`let a=async function*(){@}`:  "a",
		`x.a=function b(){@}`:         "b",
		`let a=()=>{@};@`:             "a ",
		`let a=async(b,c)=>@b+c,d=@1`: "a ",
		`let a=b=>c=>@d,e=@1`:         "-<a ",
		`x={a:()=>@1,b(){@},get c(){@},async*d(){@},"e"(){@},[f](){@}}`: "a b c d - -",
		`x=y?z:()=>@1`:      "-",
		`x=y?z=>@1:@2`:      "- ",
		`x=y?z=>w?@1:@2:@3`: "- - ",
		`f(a=>@b,@c)`:       "- ",
		`class A extends B(C){a(){@}static b=()=>@1;c=@2;#d(){@}}@`: "a<- b<- - #d<- ",
		`x={class:1};if(a){@}`:              "",
		`let a=function(){@}()`:             "-",
		`let a=(()=>{@});b=(function(){@})`: "a b",
		`let a=(()=>{@})(),b=(()=>{@}).c`:   "- -",
		`let a=(()=>{@},b)`:                 "-",
		`let a=(function(){@})()`:           "-",
		`if(a){@}for(;;){@}while(b){@}switch(c){case 1:@}try{@}catch(d){@}`: "     ",
		`for await(a of b){@}`:                    "",
		`function a(b=()=>@1){@}`:                 "b<a a",
		"function a(){return`x${b(()=>{@})}}`}@":  "-<a ",
		"let a=b=>`${@c}`,d=@1":                   "a ",
		`function a(){return/[/}"]+/.test(b)}@`:   "",
		`function a(){return b/c/d}@`:             "",
		`if(a)/}/.test(b);function c(){@}`:        "c",
		`let a=(b)/c;function d(){@}/* } */ // }`: "d",
		`let a=1_000n/.5e-3/0x1f;function b(){@}`: "b",
		"let a=b=>c\nlet d=@1":                    "",
		"let a=b=>c\n  .d(@)":                     "a",
		`function ä(){"}";'\'}';@}`:               "ä",
		`a?.b(()=>@1);c?.5:d=>@1`:                 "- -",
	} {
		if got := strings.Join(around(t, script), " "); got != want {
			t.Errorf("%s\n got %q\nwant %q", script, got, want)
		}
	}
}

func TestHostileScriptTakesLittleMemory(t *testing.T) {
	for name, script := range map[string]string{"brackets": strings.Repeat("[", 3_000_000), "functions": strings.Repeat("a=>", 3_000_000)} {
		var before, after runtime.MemStats
		runtime.ReadMemStats(&before)
		if got := readFunctions(script); got != nil {
			t.Errorf("%s: %d functions", name, len(got))
		}
		runtime.ReadMemStats(&after)
		if used := (after.TotalAlloc - before.TotalAlloc) >> 20; used > 500 {
			t.Errorf("%s: %d MB", name, used)
		}
	}
}

// No function is better than a wrong one.
func TestScriptsThatAreMisreadHaveNoFunctions(t *testing.T) {
	for _, script := range []string{`function a(){`, `function a(){]}`, `function a(){}}`, `function a(){}"`, "function a(){}`${", `function a(){}/*`, `function a(){}=/`} {
		if got := readFunctions(script); got != nil {
			t.Errorf("%s: %+v", script, got)
		}
	}
}
