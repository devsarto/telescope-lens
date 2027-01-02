// Package mask takes what looks like a secret out of a text: keys, tokens, passwords by the name in front of them, card
// numbers, e-mail addresses, and what follows a ? in an address. The rules are those of sdk/php/src/Mask.php, which runs
// on the application's server; protocol/masking.json holds examples for both, and says where they differ and why. They are
// a safety net, not a guarantee.
//
// It is its own package because two features need it: what a browser sends was masked by nobody, and the test that Lens
// writes for an issue is masked once more. It must not know what a text is for.
package mask
