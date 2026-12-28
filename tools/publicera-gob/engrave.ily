%% Loaded with -dinclude-settings. Writes where every note head comes from in
%% the source and when it sounds, plus every bar start, numbered per score.
#(define gob-port (open-output-file "moments.txt"))
#(define gob-scores 0)
#(define (gob-engraver context)
   (set! gob-scores (+ gob-scores 1))
   (let ((score gob-scores))
     (make-engraver
       (acknowledgers
         ((note-head-interface engraver grob source-engraver)
          (let ((cause (ly:grob-property grob 'cause)))
            (if (ly:stream-event? cause)
                (let ((where (ly:input-file-line-char-column (ly:event-property cause 'origin))))
                  (format gob-port "N\t~a\t~a:~a:~a\t~a\n" score
                          (basename (car where)) (cadr where) (caddr where)
                          (exact->inexact (ly:moment-main (ly:context-current-moment context))))
                  (force-output gob-port))))))
       ((stop-translation-timestep engraver)
        (if (zero? (ly:moment-main (ly:context-property context 'measurePosition)))
            (begin
              (format gob-port "B\t~a\t-\t~a\n" score
                      (exact->inexact (ly:moment-main (ly:context-current-moment context))))
              (force-output gob-port)))))))

\layout { \context { \Score \consists #gob-engraver } }
