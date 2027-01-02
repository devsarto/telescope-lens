package db

import (
	"database/sql/driver"

	"modernc.org/sqlite"
)

// AddFunction gives SQL one more function, for every file that is opened after this. It must always answer the same to the
// same values. It is for a package's init.
func AddFunction(name string, arguments int32, do func(values []driver.Value) (driver.Value, error)) {
	sqlite.MustRegisterDeterministicScalarFunction(name, arguments, func(_ *sqlite.FunctionContext, values []driver.Value) (driver.Value, error) {
		return do(values)
	})
}
