(()=>{"use strict";let n=/^["'`}{\/]*(\d+)(?:[.,](\d\d))?$/;function t(t){let o=n.exec(t);if(!o)throw SyntaxError(`not an amount: ${t}`);return Number(o[1])*100+Number(o[2]??0)}window.pay=n=>t(n.total)+t(n.shipping)})();
//# debugId=6efd1641-7f74-46bc-b934-afca3f324d5f
//# sourceMappingURL=main.5f1581d2674379f23738.js.map